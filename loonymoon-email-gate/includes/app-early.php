<?php
/**
 * App early access — "hear it first, only in the app".
 *
 * The team picks a release (it can still be a draft), uploads the full track
 * and sets a window. During the window every install of the artist's app can
 * stream the full track; outside it the app shows a countdown (before) or the
 * normal release (after). The audio never gets a public URL:
 *
 *  - The file sits in uploads/fanloop-early/ under a random 32-character name.
 *  - POST /fanloop/v1/releases/{id}/stream (window open) returns a link that
 *    expires in 30 minutes, signed with an HMAC of release id + expiry.
 *  - GET /fanloop/v1/early/{id}?exp=…&sig=… checks the signature and window,
 *    then streams the file with HTTP Range support (iOS AVPlayer needs it).
 *
 * Open to all installs: no sign-in. A signed link can be passed around for 30
 * minutes, and screen recording can't be stopped, so treat this as "first",
 * not "secure". Each stream request counts as a play on the admin screen.
 */

if (!defined('ABSPATH')) exit;

define('LMEG_APP_EARLY_OPT', 'lmeg_app_early_access');
define('LMEG_APP_EARLY_TTL', 30 * MINUTE_IN_SECONDS);

/* ---------------------------------------------------------------------------
 * Data — one option, keyed by release id:
 *   [rid => ['file' => 'fanloop-early/<rand>.m4a', 'mime' => 'audio/mp4',
 *            'start' => utc ts, 'end' => utc ts, 'plays' => int]]
 * ------------------------------------------------------------------------- */

function lmeg_app_early_all() {
    $all = get_option(LMEG_APP_EARLY_OPT, []);
    return is_array($all) ? $all : [];
}

function lmeg_app_early_get($rid) {
    $all = lmeg_app_early_all();
    return isset($all[(int) $rid]) && is_array($all[(int) $rid]) ? $all[(int) $rid] : null;
}

/** 'upcoming' | 'live' | 'ended' for a config, or null. */
function lmeg_app_early_state($cfg) {
    if (!$cfg || empty($cfg['file'])) return null;
    $now = time();
    if ($now < (int) $cfg['start']) return 'upcoming';
    if ($now < (int) $cfg['end']) return 'live';
    return 'ended';
}

/** Release ids whose window is upcoming or live (shown in the app even as drafts). */
function lmeg_app_early_active_ids() {
    $ids = [];
    foreach (lmeg_app_early_all() as $rid => $cfg) {
        $st = lmeg_app_early_state($cfg);
        if ($st === 'upcoming' || $st === 'live') $ids[] = (int) $rid;
    }
    return $ids;
}

function lmeg_app_early_iso($ts) {
    return gmdate('Y-m-d\TH:i:s\Z', (int) $ts);
}

/** The 'early' block a release carries in the API (no stream link here). */
function lmeg_app_early_json($rid) {
    $cfg = lmeg_app_early_get($rid);
    $st  = lmeg_app_early_state($cfg);
    if (!$st || $st === 'ended') return null;
    return [
        'state'     => $st,
        'starts_at' => lmeg_app_early_iso($cfg['start']),
        'ends_at'   => lmeg_app_early_iso($cfg['end']),
    ];
}

function lmeg_app_early_sig($rid, $exp) {
    return hash_hmac('sha256', 'early|' . (int) $rid . '|' . (int) $exp, wp_salt('auth'));
}

function lmeg_app_early_path($cfg) {
    $up = wp_upload_dir();
    $rel = ltrim(str_replace(['..', '\\'], '', (string) $cfg['file']), '/');
    return trailingslashit($up['basedir']) . $rel;
}

/* ---------------------------------------------------------------------------
 * REST
 * ------------------------------------------------------------------------- */

add_action('rest_api_init', function () {
    register_rest_route('fanloop/v1', '/releases/(?P<id>\d+)/stream', [
        'methods' => 'POST', 'callback' => 'lmeg_app_early_rest_link', 'permission_callback' => '__return_true',
    ]);
    register_rest_route('fanloop/v1', '/early/(?P<id>\d+)', [
        'methods' => ['GET', 'HEAD'], 'callback' => 'lmeg_app_early_rest_stream', 'permission_callback' => '__return_true',
    ]);
});

function lmeg_app_early_rest_link(WP_REST_Request $req) {
    $rid = (int) $req['id'];
    $cfg = lmeg_app_early_get($rid);
    if (lmeg_app_early_state($cfg) !== 'live') {
        return new WP_Error('not_live', 'Early listening is not open for this release.', ['status' => 403]);
    }
    $all = lmeg_app_early_all();
    $all[$rid]['plays'] = (int) ($all[$rid]['plays'] ?? 0) + 1;
    update_option(LMEG_APP_EARLY_OPT, $all, false);

    $exp = time() + LMEG_APP_EARLY_TTL;
    $url = add_query_arg(['exp' => $exp, 'sig' => lmeg_app_early_sig($rid, $exp)], rest_url('fanloop/v1/early/' . $rid));
    $res = rest_ensure_response(['url' => $url, 'expires_at' => lmeg_app_early_iso($exp), 'ends_at' => lmeg_app_early_iso($cfg['end'])]);
    $res->header('Cache-Control', 'no-store');
    return $res;
}

/** Streams the file (with Range) and exits; errors go back as JSON. */
function lmeg_app_early_rest_stream(WP_REST_Request $req) {
    $rid = (int) $req['id'];
    $exp = (int) $req->get_param('exp');
    $sig = (string) $req->get_param('sig');
    if ($exp < time() || !hash_equals(lmeg_app_early_sig($rid, $exp), $sig)) {
        return new WP_Error('expired', 'This link has expired.', ['status' => 403]);
    }
    $cfg = lmeg_app_early_get($rid);
    if (lmeg_app_early_state($cfg) !== 'live') {
        return new WP_Error('not_live', 'Early listening is not open for this release.', ['status' => 403]);
    }
    $path = lmeg_app_early_path($cfg);
    if (!is_file($path) || !is_readable($path)) {
        return new WP_Error('missing', 'Audio file missing.', ['status' => 404]);
    }

    $size  = filesize($path);
    $start = 0;
    $end   = $size - 1;
    $code  = 200;
    if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] === '' && $m[2] !== '') {            // last N bytes
            $start = max(0, $size - (int) $m[2]);
        } else {
            $start = (int) $m[1];
            if ($m[2] !== '') $end = min((int) $m[2], $size - 1);
        }
        if ($start > $end || $start >= $size) {
            status_header(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $code = 206;
    }

    while (ob_get_level()) ob_end_clean();
    status_header($code);
    header('Content-Type: ' . ($cfg['mime'] ?? 'audio/mpeg'));
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . ($end - $start + 1));
    header('Cache-Control: private, no-store');
    header('Content-Disposition: inline');
    header('X-Content-Type-Options: nosniff');
    if ($code === 206) header("Content-Range: bytes $start-$end/$size");
    if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;

    $fh = fopen($path, 'rb');
    fseek($fh, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fh) && !connection_aborted()) {
        $chunk = fread($fh, (int) min(65536, $left));
        if ($chunk === false) break;
        echo $chunk;
        flush();
        $left -= strlen($chunk);
    }
    fclose($fh);
    exit;
}

/* ---------------------------------------------------------------------------
 * Admin — Fanloop › App early access
 * ------------------------------------------------------------------------- */

add_action('admin_menu', function () {
    add_submenu_page('lmeg', 'App early access', 'App early access', 'manage_options', 'lmeg-app-early', 'lmeg_app_early_admin_page');
}, 29);

function lmeg_app_early_store_upload($file) {
    $ext   = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    $mimes = ['mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav'];
    if (!isset($mimes[$ext])) return new WP_Error('type', 'Upload an MP3, M4A, AAC or WAV file.');
    if (!empty($file['error'])) return new WP_Error('upload', 'The upload failed (error ' . (int) $file['error'] . '). The file may be over the server limit of ' . size_format(wp_max_upload_size()) . '.');
    $up  = wp_upload_dir();
    $dir = trailingslashit($up['basedir']) . 'fanloop-early';
    if (!is_dir($dir)) wp_mkdir_p($dir);
    if (!file_exists($dir . '/index.php')) file_put_contents($dir . '/index.php', "<?php // Silence.\n");
    if (!file_exists($dir . '/.htaccess')) file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    $name = wp_generate_password(32, false, false) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) return new WP_Error('move', 'Could not save the file.');
    return ['file' => 'fanloop-early/' . $name, 'mime' => $mimes[$ext]];
}

function lmeg_app_early_admin_page() {
    if (!current_user_can('manage_options')) return;
    $notice = '';
    $all = lmeg_app_early_all();

    if (($_POST['lmeg_early_action'] ?? '') === 'save' && check_admin_referer('lmeg_early_save', 'lmeg_early_nonce')) {
        $rid   = (int) ($_POST['release_id'] ?? 0);
        $start = sanitize_text_field(wp_unslash($_POST['start'] ?? ''));
        $end   = sanitize_text_field(wp_unslash($_POST['end'] ?? ''));
        $s_ts  = $start ? strtotime(get_gmt_from_date(str_replace('T', ' ', $start) . ':00')) : 0;
        $e_ts  = $end ? strtotime(get_gmt_from_date(str_replace('T', ' ', $end) . ':00')) : 0;
        $cfg   = $all[$rid] ?? ['plays' => 0];
        $err   = '';
        if (!$rid || !lmeg_release_get($rid)) $err = 'Pick a release.';
        elseif (!$s_ts || !$e_ts || $e_ts <= $s_ts) $err = 'Set a start and an end after it.';
        if (!$err && !empty($_FILES['audio']['name'])) {
            $stored = lmeg_app_early_store_upload($_FILES['audio']);
            if (is_wp_error($stored)) $err = $stored->get_error_message();
            else {
                if (!empty($cfg['file'])) @unlink(lmeg_app_early_path($cfg));
                $cfg = array_merge($cfg, $stored);
            }
        }
        if (!$err && empty($cfg['file'])) $err = 'Upload the full track.';
        if ($err) {
            $notice = '<div class="notice notice-error"><p>' . esc_html($err) . '</p></div>';
        } else {
            $cfg['start'] = $s_ts;
            $cfg['end']   = $e_ts;
            $all[$rid]    = $cfg;
            update_option(LMEG_APP_EARLY_OPT, $all, false);
            $notice = '<div class="notice notice-success"><p>Saved. The app shows it the next time a fan opens or refreshes a screen.</p></div>';
        }
    }

    if (($_POST['lmeg_early_action'] ?? '') === 'remove' && check_admin_referer('lmeg_early_remove', 'lmeg_early_rm_nonce')) {
        $rid = (int) ($_POST['release_id'] ?? 0);
        if (isset($all[$rid])) {
            if (!empty($all[$rid]['file'])) @unlink(lmeg_app_early_path($all[$rid]));
            unset($all[$rid]);
            update_option(LMEG_APP_EARLY_OPT, $all, false);
            $notice = '<div class="notice notice-success"><p>Early access removed and the audio file deleted.</p></div>';
        }
    }

    $edit_id  = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
    $edit     = $edit_id ? ($all[$edit_id] ?? null) : null;
    $releases = function_exists('lmeg_releases_all') ? lmeg_releases_all(500) : [];
    $fmt      = function ($ts) { return $ts ? get_date_from_gmt(gmdate('Y-m-d H:i:s', (int) $ts), 'Y-m-d\TH:i') : ''; };
    $label    = ['upcoming' => 'Counting down', 'live' => 'Live in the app', 'ended' => 'Ended'];
    ?>
    <div class="wrap">
        <h1>App early access</h1>
        <p style="max-width:720px;">Let every install of the app stream a full track before it is out anywhere else. Before the start the app shows a countdown on Home and on the release; during the window the track plays in full, stream-only; after the end the release goes back to normal. The release can still be a draft.</p>
        <?php echo $notice; ?>

        <?php if ($all) : ?>
        <table class="widefat striped" style="max-width:960px;margin:16px 0 28px;">
            <thead><tr><th>Release</th><th>Window</th><th>Status</th><th>Plays</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($all as $rid => $cfg) : $r = lmeg_release_get($rid); $st = lmeg_app_early_state($cfg); ?>
                <tr>
                    <td><strong><?php echo esc_html($r ? $r->title : '#' . $rid); ?></strong></td>
                    <td><?php echo esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', (int) $cfg['start']), 'M j, g:i A') . ' → ' . get_date_from_gmt(gmdate('Y-m-d H:i:s', (int) $cfg['end']), 'M j, g:i A')); ?></td>
                    <td><?php echo esc_html($label[$st] ?? '—'); ?></td>
                    <td><?php echo (int) ($cfg['plays'] ?? 0); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=lmeg-app-early&edit=' . (int) $rid)); ?>">Edit</a>
                        <form method="post" style="display:inline;" onsubmit="return confirm('Remove early access and delete the uploaded audio?');">
                            <?php wp_nonce_field('lmeg_early_remove', 'lmeg_early_rm_nonce'); ?>
                            <input type="hidden" name="lmeg_early_action" value="remove">
                            <input type="hidden" name="release_id" value="<?php echo (int) $rid; ?>">
                            <button class="button-link-delete" style="margin-left:8px;">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <h2><?php echo $edit ? 'Edit early access' : 'Add early access'; ?></h2>
        <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('lmeg_early_save', 'lmeg_early_nonce'); ?>
            <input type="hidden" name="lmeg_early_action" value="save">
            <table class="form-table" role="presentation">
                <tr><th scope="row"><label for="lmeg-early-rel">Release</label></th><td>
                    <select id="lmeg-early-rel" name="release_id" required>
                        <option value="">Choose…</option>
                        <?php foreach ($releases as $r) : ?>
                            <option value="<?php echo (int) $r->id; ?>" <?php selected($edit_id, (int) $r->id); ?>><?php echo esc_html($r->title . ($r->status === 'draft' ? ' (draft)' : '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                </td></tr>
                <tr><th scope="row"><label for="lmeg-early-audio">Full track</label></th><td>
                    <input id="lmeg-early-audio" type="file" name="audio" accept=".mp3,.m4a,.aac,.wav,audio/*" <?php echo $edit ? '' : 'required'; ?>>
                    <p class="description">MP3 or M4A (AAC) streams best. Max upload on this server: <?php echo esc_html(size_format(wp_max_upload_size())); ?>.<?php echo $edit ? ' Leave empty to keep the current file.' : ''; ?></p>
                </td></tr>
                <tr><th scope="row"><label for="lmeg-early-start">Unlocks</label></th><td>
                    <input id="lmeg-early-start" type="datetime-local" name="start" required value="<?php echo esc_attr($edit ? $fmt($edit['start']) : ''); ?>">
                </td></tr>
                <tr><th scope="row"><label for="lmeg-early-end">Ends</label></th><td>
                    <input id="lmeg-early-end" type="datetime-local" name="end" required value="<?php echo esc_attr($edit ? $fmt($edit['end']) : ''); ?>">
                    <p class="description">Usually the release date and time on the streaming platforms. Times are <?php echo esc_html(wp_timezone_string()); ?>.</p>
                </td></tr>
            </table>
            <?php submit_button($edit ? 'Save changes' : 'Add early access'); ?>
        </form>
    </div>
    <?php
}
