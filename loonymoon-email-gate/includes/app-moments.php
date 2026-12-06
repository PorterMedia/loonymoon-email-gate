<?php
/**
 * Moments — fans at a show post photos and video; the band features the best.
 *
 * Flow (THN-APP-BUILD.md section 4):
 *  1. Check in to the show: the code the band announces from stage, or the
 *     rotating stage code / QR shown on Fanloop › Moments › Stage screen
 *     (changes every 10 minutes). Location check-in comes later.
 *  2. Post one photo or video with the consent line ("The artist can repost
 *     this with credit"). Photos are resized to 1600 px and their metadata
 *     (including GPS) stripped. It goes in as pending unless auto-approve is on.
 *  3. The team approves, features, hides, downloads, deletes or bans in
 *     Fanloop › Moments. Fans like and report; three reports hide a moment
 *     until the team looks at it.
 *
 * Until accounts land (Phase 2) a fan is identified by the app's install id,
 * sent as the X-Fanloop-Device header, and types a display handle. The tables
 * already carry a fan_id column for Phase 2. Files live in
 * uploads/fanloop-moments/<show>/ under random names (Spaces + transcoding later).
 */

if (!defined('ABSPATH')) exit;

define('LMEG_MOMENTS_DB_VERSION', '1');
define('LMEG_MOMENTS_SHOW_OPT', 'lmeg_app_show_moments');
define('LMEG_MOMENTS_REPORT_HIDE', 3);

function lmeg_moments_t($name) {
    global $wpdb;
    return $wpdb->prefix . 'lmeg_' . $name;
}

add_action('init', 'lmeg_moments_maybe_install', 1);
function lmeg_moments_maybe_install() {
    if (get_option('lmeg_moments_db_version') === LMEG_MOMENTS_DB_VERSION) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    $m = lmeg_moments_t('moments');
    $k = lmeg_moments_t('checkins');
    $l = lmeg_moments_t('moment_likes');
    $r = lmeg_moments_t('moment_reports');
    $b = lmeg_moments_t('moment_bans');
    dbDelta("CREATE TABLE $m (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        show_id BIGINT UNSIGNED NOT NULL,
        fan_id BIGINT UNSIGNED DEFAULT NULL,
        device_id VARCHAR(64) NOT NULL DEFAULT '',
        handle VARCHAR(40) NOT NULL DEFAULT '',
        media_key VARCHAR(255) NOT NULL DEFAULT '',
        mime VARCHAR(40) NOT NULL DEFAULT '',
        type VARCHAR(8) NOT NULL DEFAULT 'photo',
        width INT UNSIGNED NOT NULL DEFAULT 0,
        height INT UNSIGNED NOT NULL DEFAULT 0,
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        featured TINYINT(1) NOT NULL DEFAULT 0,
        likes INT UNSIGNED NOT NULL DEFAULT 0,
        reports INT UNSIGNED NOT NULL DEFAULT 0,
        consent_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY show_status (show_id, status),
        KEY device_id (device_id)
    ) $c;");
    dbDelta("CREATE TABLE $k (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        show_id BIGINT UNSIGNED NOT NULL,
        fan_id BIGINT UNSIGNED DEFAULT NULL,
        device_id VARCHAR(64) NOT NULL DEFAULT '',
        method VARCHAR(8) NOT NULL DEFAULT 'code',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY show_device (show_id, device_id)
    ) $c;");
    dbDelta("CREATE TABLE $l (
        moment_id BIGINT UNSIGNED NOT NULL,
        device_id VARCHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (moment_id, device_id)
    ) $c;");
    dbDelta("CREATE TABLE $r (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        moment_id BIGINT UNSIGNED NOT NULL,
        device_id VARCHAR(64) NOT NULL DEFAULT '',
        reason VARCHAR(40) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY moment_id (moment_id)
    ) $c;");
    dbDelta("CREATE TABLE $b (
        device_id VARCHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (device_id)
    ) $c;");
    update_option('lmeg_moments_db_version', LMEG_MOMENTS_DB_VERSION);
}

/* ---------------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------------- */

function lmeg_moments_device(WP_REST_Request $req) {
    $d = (string) $req->get_header('x_fanloop_device');
    return preg_match('/^[A-Za-z0-9-]{8,64}$/', $d) ? $d : '';
}

function lmeg_moments_show($id) {
    global $wpdb;
    $t = $wpdb->prefix . 'lmeg_tour_dates';
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $id));
}

/** Per-show settings: announced code + auto-approve. */
function lmeg_moments_show_cfg($show_id) {
    $all = get_option(LMEG_MOMENTS_SHOW_OPT, []);
    $cfg = is_array($all) && isset($all[(int) $show_id]) ? (array) $all[(int) $show_id] : [];
    return ['code' => strtoupper((string) ($cfg['code'] ?? '')), 'auto' => !empty($cfg['auto'])];
}

/**
 * Check-in and posting windows, as UTC timestamps. Check-in: noon on show day
 * until 4 AM the next morning (site time). Posting: until 3 days after.
 */
function lmeg_moments_windows($show) {
    $day = substr((string) $show->show_date, 0, 10);
    $tz  = wp_timezone();
    $open  = (new DateTimeImmutable($day . ' 12:00:00', $tz))->getTimestamp();
    $close = (new DateTimeImmutable($day . ' 04:00:00', $tz))->modify('+1 day')->getTimestamp();
    return ['checkin_open' => $open, 'checkin_close' => $close, 'post_close' => $close + 3 * DAY_IN_SECONDS];
}

/** The rotating stage code for a 10-minute slot (unambiguous letters + digits). */
function lmeg_moments_stage_code($show_id, $slot = null) {
    $slot  = $slot ?? (int) floor(time() / 600);
    $h     = hash_hmac('sha256', 'stage|' . (int) $show_id . '|' . $slot, wp_salt('auth'));
    $alpha = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < 6; $i++) $out .= $alpha[hexdec(substr($h, $i * 2, 2)) % strlen($alpha)];
    return $out;
}

function lmeg_moments_is_checked_in($show_id, $device) {
    if ($device === '') return false;
    global $wpdb;
    $t = lmeg_moments_t('checkins');
    return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $t WHERE show_id = %d AND device_id = %s", (int) $show_id, $device));
}

function lmeg_moments_is_banned($device) {
    if ($device === '') return false;
    global $wpdb;
    $t = lmeg_moments_t('moment_bans');
    return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $t WHERE device_id = %s", $device));
}

function lmeg_moments_url($row) {
    $up = wp_upload_dir();
    return trailingslashit($up['baseurl']) . ltrim($row->media_key, '/');
}

function lmeg_moments_path($row) {
    $up = wp_upload_dir();
    return trailingslashit($up['basedir']) . ltrim(str_replace(['..', '\\'], '', $row->media_key), '/');
}

function lmeg_moments_json($row, $device = '', $liked_ids = []) {
    return [
        'id'         => (int) $row->id,
        'show_id'    => (int) $row->show_id,
        'type'       => $row->type,
        'url'        => lmeg_moments_url($row),
        'width'      => (int) $row->width,
        'height'     => (int) $row->height,
        'handle'     => $row->handle !== '' ? $row->handle : 'Fan',
        'likes'      => (int) $row->likes,
        'liked'      => in_array((int) $row->id, $liked_ids, true),
        'featured'   => (bool) $row->featured,
        'status'     => $row->status,
        'mine'       => $device !== '' && hash_equals((string) $row->device_id, $device),
        'created_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime(get_gmt_from_date($row->created_at))),
    ];
}

/** Approved moments for a show (for counts on show rows). */
function lmeg_app_moments_count($show_id) {
    global $wpdb;
    $t = lmeg_moments_t('moments');
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE show_id = %d AND status = 'approved'", (int) $show_id));
}

/** Featured moments from the most recent show that has any (Home strip). */
function lmeg_app_moments_featured_recent($limit = 10) {
    global $wpdb;
    $m = lmeg_moments_t('moments');
    $show_id = (int) $wpdb->get_var("SELECT show_id FROM $m WHERE status = 'approved' AND featured = 1 ORDER BY created_at DESC LIMIT 1");
    if (!$show_id) return null;
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $m WHERE show_id = %d AND status = 'approved' AND featured = 1 ORDER BY created_at DESC LIMIT %d", $show_id, (int) $limit
    ));
    $show = lmeg_moments_show($show_id);
    return [
        'show_id' => $show_id,
        'venue'   => $show ? (string) $show->venue : '',
        'city'    => $show ? (string) $show->city : '',
        'items'   => array_map(function ($r) { return lmeg_moments_json($r); }, (array) $rows),
    ];
}

/* ---------------------------------------------------------------------------
 * REST
 * ------------------------------------------------------------------------- */

add_action('rest_api_init', function () {
    $ns = 'fanloop/v1';
    $open = '__return_true';
    register_rest_route($ns, '/shows/(?P<id>\d+)/checkin', ['methods' => 'POST', 'callback' => 'lmeg_moments_rest_checkin', 'permission_callback' => $open]);
    register_rest_route($ns, '/shows/(?P<id>\d+)/moments', [
        ['methods' => 'GET', 'callback' => 'lmeg_moments_rest_list', 'permission_callback' => $open],
        ['methods' => 'POST', 'callback' => 'lmeg_moments_rest_create', 'permission_callback' => $open],
    ]);
    register_rest_route($ns, '/moments/(?P<id>\d+)/like', ['methods' => 'POST', 'callback' => 'lmeg_moments_rest_like', 'permission_callback' => $open]);
    register_rest_route($ns, '/moments/(?P<id>\d+)/report', ['methods' => 'POST', 'callback' => 'lmeg_moments_rest_report', 'permission_callback' => $open]);
});

function lmeg_moments_err($code, $msg, $status = 400) {
    return new WP_Error($code, $msg, ['status' => $status]);
}

function lmeg_moments_rest_checkin(WP_REST_Request $req) {
    $show = lmeg_moments_show((int) $req['id']);
    if (!$show) return lmeg_moments_err('not_found', 'Show not found.', 404);
    $device = lmeg_moments_device($req);
    if ($device === '') return lmeg_moments_err('device', 'Missing install id.');
    $w = lmeg_moments_windows($show);
    if (time() < $w['checkin_open']) return lmeg_moments_err('early', 'Check-in opens on the day of the show.', 403);
    if (time() > $w['checkin_close']) return lmeg_moments_err('closed', 'Check-in for this show has closed.', 403);

    $given  = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($req->get_param('code') ?? $req->get_param('token') ?? '')));
    $method = $req->get_param('method') === 'qr' ? 'qr' : 'code';
    $cfg    = lmeg_moments_show_cfg($show->id);
    $slot   = (int) floor(time() / 600);
    $ok = $given !== '' && (
        ($cfg['code'] !== '' && hash_equals($cfg['code'], $given)) ||
        hash_equals(lmeg_moments_stage_code($show->id, $slot), $given) ||
        hash_equals(lmeg_moments_stage_code($show->id, $slot - 1), $given)
    );
    if (!$ok) return lmeg_moments_err('bad_code', 'That code didn’t match. Check the stage screen and try again.', 403);

    global $wpdb;
    $t = lmeg_moments_t('checkins');
    $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO $t (show_id, device_id, method, created_at) VALUES (%d, %s, %s, %s)",
        (int) $show->id, $device, $method, current_time('mysql')
    ));
    return rest_ensure_response(['checked_in' => true, 'method' => $method]);
}

function lmeg_moments_rest_list(WP_REST_Request $req) {
    $show = lmeg_moments_show((int) $req['id']);
    if (!$show) return lmeg_moments_err('not_found', 'Show not found.', 404);
    $device = lmeg_moments_device($req);
    global $wpdb;
    $m = lmeg_moments_t('moments');
    $rows = (array) $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $m WHERE show_id = %d AND (status = 'approved' OR (device_id = %s AND device_id <> '' AND status = 'pending'))
         ORDER BY featured DESC, created_at DESC LIMIT 200",
        (int) $show->id, $device
    ));
    $liked = [];
    if ($device !== '' && $rows) {
        $l = lmeg_moments_t('moment_likes');
        $liked = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT moment_id FROM $l WHERE device_id = %s", $device)));
    }
    $w  = lmeg_moments_windows($show);
    $in = lmeg_moments_is_checked_in($show->id, $device);
    $items = array_map(function ($r) use ($device, $liked) { return lmeg_moments_json($r, $device, $liked); }, $rows);
    $res = rest_ensure_response([
        'checked_in'    => $in,
        'checkin_open'  => time() >= $w['checkin_open'] && time() <= $w['checkin_close'],
        'can_post'      => $in && time() <= $w['post_close'] && !lmeg_moments_is_banned($device),
        'checkin_opens' => gmdate('Y-m-d\TH:i:s\Z', $w['checkin_open']),
        'post_closes'   => gmdate('Y-m-d\TH:i:s\Z', $w['post_close']),
        'featured'      => array_values(array_filter($items, function ($i) { return $i['featured'] && $i['status'] === 'approved'; })),
        'items'         => array_values(array_filter($items, function ($i) { return !$i['featured'] || $i['status'] !== 'approved'; })),
    ]);
    $res->header('Cache-Control', 'no-cache, max-age=0');
    return $res;
}

function lmeg_moments_rest_create(WP_REST_Request $req) {
    $show = lmeg_moments_show((int) $req['id']);
    if (!$show) return lmeg_moments_err('not_found', 'Show not found.', 404);
    $device = lmeg_moments_device($req);
    if (!lmeg_moments_is_checked_in($show->id, $device)) return lmeg_moments_err('not_checked_in', 'Check in to the show first.', 403);
    if (lmeg_moments_is_banned($device)) return lmeg_moments_err('banned', 'Posting is turned off for this app.', 403);
    $w = lmeg_moments_windows($show);
    if (time() > $w['post_close']) return lmeg_moments_err('closed', 'Moments for this show have closed.', 403);
    if (!$req->get_param('consent')) return lmeg_moments_err('consent', 'Please accept the repost line first.');

    $files = $req->get_file_params();
    $file  = $files['file'] ?? null;
    if (!$file || !empty($file['error']) || !is_uploaded_file($file['tmp_name'])) {
        return lmeg_moments_err('upload', 'The upload didn’t come through. Try again on a stronger connection.');
    }
    $ext   = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    $photo = in_array($ext, ['jpg', 'jpeg', 'png', 'heic', 'webp'], true);
    $video = in_array($ext, ['mp4', 'mov', 'm4v'], true);
    if (!$photo && !$video) return lmeg_moments_err('type', 'Post a photo (JPG, PNG, HEIC) or a video (MP4, MOV).');
    if ($photo && $file['size'] > 25 * MB_IN_BYTES) return lmeg_moments_err('size', 'Photos can be up to 25 MB.');
    if ($video && $file['size'] > 200 * MB_IN_BYTES) return lmeg_moments_err('size', 'Videos can be up to 200 MB.');

    $up  = wp_upload_dir();
    $rel = 'fanloop-moments/' . (int) $show->id;
    $dir = trailingslashit($up['basedir']) . $rel;
    if (!is_dir($dir)) wp_mkdir_p($dir);
    if (!file_exists($dir . '/index.php')) file_put_contents($dir . '/index.php', "<?php // Silence.\n");
    $base = wp_generate_password(24, false, false);
    $width = $height = 0;

    if ($photo) {
        // Resize and re-save as JPEG: smaller, and drops metadata such as GPS.
        $ed = wp_get_image_editor($file['tmp_name']);
        if (is_wp_error($ed)) return lmeg_moments_err('image', 'That photo couldn’t be read.');
        $ed->resize(1600, 1600, false);
        $ed->set_quality(82);
        $saved = $ed->save($dir . '/' . $base . '.jpg', 'image/jpeg');
        if (is_wp_error($saved)) return lmeg_moments_err('image', 'That photo couldn’t be saved.');
        $key = $rel . '/' . $base . '.jpg';
        $mime = 'image/jpeg';
        $width = (int) $saved['width'];
        $height = (int) $saved['height'];
    } else {
        $key = $rel . '/' . $base . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $base . '.' . $ext)) return lmeg_moments_err('upload', 'Could not save the video.');
        $mime = $ext === 'mp4' || $ext === 'm4v' ? 'video/mp4' : 'video/quicktime';
    }

    $handle = trim(preg_replace('/[^\p{L}\p{N} ._\-@]/u', '', (string) $req->get_param('handle')));
    $handle = mb_substr($handle, 0, 40);
    $cfg = lmeg_moments_show_cfg($show->id);
    global $wpdb;
    $m = lmeg_moments_t('moments');
    $wpdb->insert($m, [
        'show_id' => (int) $show->id, 'device_id' => $device, 'handle' => $handle,
        'media_key' => $key, 'mime' => $mime, 'type' => $photo ? 'photo' : 'video',
        'width' => $width, 'height' => $height,
        'status' => $cfg['auto'] ? 'approved' : 'pending',
        'consent_at' => current_time('mysql'), 'created_at' => current_time('mysql'),
    ]);
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $m WHERE id = %d", (int) $wpdb->insert_id));
    return rest_ensure_response(lmeg_moments_json($row, $device));
}

function lmeg_moments_rest_like(WP_REST_Request $req) {
    $device = lmeg_moments_device($req);
    if ($device === '') return lmeg_moments_err('device', 'Missing install id.');
    global $wpdb;
    $m = lmeg_moments_t('moments');
    $l = lmeg_moments_t('moment_likes');
    $id = (int) $req['id'];
    if (!$wpdb->get_var($wpdb->prepare("SELECT 1 FROM $m WHERE id = %d AND status = 'approved'", $id))) return lmeg_moments_err('not_found', 'Moment not found.', 404);
    $had = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM $l WHERE moment_id = %d AND device_id = %s", $id, $device));
    if ($had) $wpdb->delete($l, ['moment_id' => $id, 'device_id' => $device]);
    else $wpdb->insert($l, ['moment_id' => $id, 'device_id' => $device, 'created_at' => current_time('mysql')]);
    $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $l WHERE moment_id = %d", $id));
    $wpdb->update($m, ['likes' => $n], ['id' => $id]);
    return rest_ensure_response(['likes' => $n, 'liked' => !$had]);
}

function lmeg_moments_rest_report(WP_REST_Request $req) {
    global $wpdb;
    $m = lmeg_moments_t('moments');
    $r = lmeg_moments_t('moment_reports');
    $id = (int) $req['id'];
    if (!$wpdb->get_var($wpdb->prepare("SELECT 1 FROM $m WHERE id = %d", $id))) return lmeg_moments_err('not_found', 'Moment not found.', 404);
    $reason = sanitize_key((string) $req->get_param('reason')) ?: 'other';
    $wpdb->insert($r, ['moment_id' => $id, 'device_id' => lmeg_moments_device($req), 'reason' => mb_substr($reason, 0, 40), 'created_at' => current_time('mysql')]);
    $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $r WHERE moment_id = %d", $id));
    $upd = ['reports' => $n];
    if ($n >= LMEG_MOMENTS_REPORT_HIDE) $upd['status'] = 'hidden'; // stays hidden until the team reviews it
    $wpdb->update($m, $upd, ['id' => $id]);
    return rest_ensure_response(['reported' => true]);
}

/* ---------------------------------------------------------------------------
 * Admin — Fanloop › Moments (review queue, per-show settings, stage screen)
 * ------------------------------------------------------------------------- */

add_action('admin_menu', function () {
    add_submenu_page('lmeg', 'Moments', 'Moments', 'manage_options', 'lmeg-moments', 'lmeg_moments_admin_page');
}, 29);

/** Full-screen stage page: rotating code + QR, refreshes itself every minute. */
add_action('admin_post_lmeg_moments_stage', function () {
    if (!current_user_can('manage_options')) wp_die('nope');
    $show = lmeg_moments_show((int) ($_GET['show'] ?? 0));
    if (!$show) wp_die('Show not found.');
    $code = lmeg_moments_stage_code($show->id);
    $link = 'thn://show/' . (int) $show->id . '?checkin=' . $code;
    $qr   = function_exists('lmeg_qr_svg') ? lmeg_qr_svg($link, ['size' => 420]) : '';
    $left = 600 - (time() % 600);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="refresh" content="' . (int) min(60, $left) . '"><title>Check in</title>'
       . '<style>body{margin:0;background:#0b0b0b;color:#f2f1ec;font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;gap:64px;flex-wrap:wrap;text-align:center}'
       . '.qr{background:#fff;padding:24px;border-radius:24px}.qr svg{width:420px;height:420px;display:block}'
       . 'h1{font-size:40px;margin:0 0 12px;letter-spacing:.04em}.code{font-family:ui-monospace,monospace;font-size:120px;letter-spacing:.12em;color:#b58cff;margin:8px 0}p{font-size:22px;color:#a8a6b2;margin:0}</style></head><body>'
       . '<div class="qr">' . $qr . '</div><div><h1>CHECK IN TO POST YOUR MOMENTS</h1><p>Open the app › Shows › ' . esc_html($show->venue) . '</p><div class="code">' . esc_html($code) . '</div><p>Code changes every 10 minutes</p></div></body></html>';
    exit;
});

function lmeg_moments_admin_page() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $m = lmeg_moments_t('moments');
    $tour = $wpdb->prefix . 'lmeg_tour_dates';
    $shows = (array) $wpdb->get_results("SELECT * FROM $tour ORDER BY show_date DESC LIMIT 60");
    $today = current_time('Y-m-d');
    $show_id = isset($_GET['show']) ? (int) $_GET['show'] : 0;
    if (!$show_id) {
        foreach ($shows as $s) { if (substr($s->show_date, 0, 10) <= $today) { $show_id = (int) $s->id; break; } }
        if (!$show_id && $shows) $show_id = (int) end($shows)->id;
    }
    $notice = '';

    if (!empty($_POST['lmeg_moments_action']) && check_admin_referer('lmeg_moments', 'lmeg_moments_nonce')) {
        $act = sanitize_key($_POST['lmeg_moments_action']);
        $id  = (int) ($_POST['moment_id'] ?? 0);
        $row = $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $m WHERE id = %d", $id)) : null;
        if ($act === 'settings') {
            $all = get_option(LMEG_MOMENTS_SHOW_OPT, []);
            if (!is_array($all)) $all = [];
            $all[$show_id] = [
                'code' => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash($_POST['code'] ?? ''))),
                'auto' => !empty($_POST['auto']) ? 1 : 0,
            ];
            update_option(LMEG_MOMENTS_SHOW_OPT, $all, false);
            $notice = 'Show settings saved.';
        } elseif ($row && $act === 'approve') { $wpdb->update($m, ['status' => 'approved'], ['id' => $id]); $notice = 'Approved.'; }
        elseif ($row && $act === 'feature') { $wpdb->update($m, ['status' => 'approved', 'featured' => $row->featured ? 0 : 1], ['id' => $id]); $notice = $row->featured ? 'No longer featured.' : 'Featured: it shows first as “Picked by the band”.'; }
        elseif ($row && $act === 'hide') { $wpdb->update($m, ['status' => 'hidden', 'featured' => 0], ['id' => $id]); $notice = 'Hidden from the app.'; }
        elseif ($row && $act === 'delete') { @unlink(lmeg_moments_path($row)); $wpdb->delete($m, ['id' => $id]); $notice = 'Deleted, with its file.'; }
        elseif ($row && $act === 'ban' && $row->device_id !== '') {
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO " . lmeg_moments_t('moment_bans') . " (device_id, created_at) VALUES (%s, %s)", $row->device_id, current_time('mysql')));
            $wpdb->update($m, ['status' => 'hidden', 'featured' => 0], ['device_id' => $row->device_id]);
            $notice = 'Banned: everything from that install is hidden and it can no longer post.';
        }
    }

    $cfg  = lmeg_moments_show_cfg($show_id);
    $filter = isset($_GET['status']) ? sanitize_key($_GET['status']) : 'pending';
    $where = $filter === 'all' ? '' : $wpdb->prepare(' AND status = %s', $filter);
    $rows = $show_id ? (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM $m WHERE show_id = %d", $show_id) . $where . ' ORDER BY featured DESC, created_at DESC LIMIT 300') : [];
    $counts = [];
    foreach (['pending', 'approved', 'hidden'] as $st) {
        $counts[$st] = $show_id ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $m WHERE show_id = %d AND status = %s", $show_id, $st)) : 0;
    }
    $base = admin_url('admin.php?page=lmeg-moments&show=' . $show_id);
    $btn = function ($act, $label, $id, $cls = 'button') {
        return '<form method="post" style="display:inline">' . wp_nonce_field('lmeg_moments', 'lmeg_moments_nonce', true, false)
            . '<input type="hidden" name="lmeg_moments_action" value="' . esc_attr($act) . '"><input type="hidden" name="moment_id" value="' . (int) $id . '">'
            . '<button class="' . esc_attr($cls) . '"' . ($act === 'delete' || $act === 'ban' ? ' onclick="return confirm(\'Are you sure?\')"' : '') . '>' . esc_html($label) . '</button></form> ';
    };
    ?>
    <div class="wrap">
        <h1>Moments</h1>
        <p style="max-width:760px;">Photos and video fans post from a show. Fans check in with the code you announce, or the rotating code on the stage screen, then post. New posts wait here until you approve them, unless auto-approve is on. Featured posts show first in the app as “Picked by the band”.</p>
        <?php if ($notice) echo '<div class="notice notice-success"><p>' . esc_html($notice) . '</p></div>'; ?>

        <form method="get" style="margin:12px 0;">
            <input type="hidden" name="page" value="lmeg-moments">
            <label for="lmeg-moments-show"><strong>Show</strong></label>
            <select id="lmeg-moments-show" name="show" onchange="this.form.submit()">
                <?php foreach ($shows as $s) : ?>
                    <option value="<?php echo (int) $s->id; ?>" <?php selected($show_id, (int) $s->id); ?>><?php echo esc_html(date_i18n('M j, Y', strtotime($s->show_date)) . ' · ' . $s->venue . ', ' . $s->city); ?></option>
                <?php endforeach; ?>
            </select>
        </form>

        <?php if ($show_id) : ?>
        <div style="display:flex;gap:24px;flex-wrap:wrap;align-items:flex-start;margin:16px 0 24px;">
            <form method="post" style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;min-width:320px;">
                <?php wp_nonce_field('lmeg_moments', 'lmeg_moments_nonce'); ?>
                <input type="hidden" name="lmeg_moments_action" value="settings">
                <p style="margin-top:0;"><label><strong>Check-in code you announce</strong><br><input type="text" name="code" value="<?php echo esc_attr($cfg['code']); ?>" placeholder="e.g. POWWOW" style="text-transform:uppercase;width:220px;"></label></p>
                <p><label><input type="checkbox" name="auto" value="1" <?php checked($cfg['auto']); ?>> Auto-approve posts for this show</label></p>
                <?php submit_button('Save show settings', 'secondary', 'submit', false); ?>
            </form>
            <div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;min-width:280px;">
                <p style="margin-top:0;"><strong>Stage code right now:</strong> <code style="font-size:18px;"><?php echo esc_html(lmeg_moments_stage_code($show_id)); ?></code></p>
                <p>Changes every 10 minutes. Put the stage screen on the venue screens or the merch table.</p>
                <a class="button button-primary" target="_blank" href="<?php echo esc_url(admin_url('admin-post.php?action=lmeg_moments_stage&show=' . $show_id)); ?>">Open stage screen</a>
            </div>
        </div>

        <ul class="subsubsub" style="float:none;margin-bottom:12px;">
            <?php foreach (['pending' => 'Waiting', 'approved' => 'Approved', 'hidden' => 'Hidden', 'all' => 'All'] as $k => $lab) : ?>
                <li><a href="<?php echo esc_url($base . '&status=' . $k); ?>" <?php echo $filter === $k ? 'class="current"' : ''; ?>><?php echo esc_html($lab); ?><?php echo isset($counts[$k]) ? ' (' . (int) $counts[$k] . ')' : ''; ?></a><?php echo $k !== 'all' ? ' |' : ''; ?></li>
            <?php endforeach; ?>
        </ul>

        <?php if (!$rows) : ?>
            <p>Nothing here yet.</p>
        <?php else : ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:16px;">
            <?php foreach ($rows as $r) : $url = lmeg_moments_url($r); ?>
            <div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;overflow:hidden;">
                <div style="aspect-ratio:1;background:#111;display:flex;align-items:center;justify-content:center;">
                    <?php if ($r->type === 'photo') : ?><img src="<?php echo esc_url($url); ?>" alt="" style="width:100%;height:100%;object-fit:cover;">
                    <?php else : ?><video src="<?php echo esc_url($url); ?>" controls preload="metadata" style="width:100%;height:100%;object-fit:cover;"></video><?php endif; ?>
                </div>
                <div style="padding:10px 12px;">
                    <strong><?php echo esc_html($r->handle !== '' ? $r->handle : 'Fan'); ?></strong>
                    <span style="color:#50575e;"> · <?php echo esc_html(ucfirst($r->status)); ?><?php echo $r->featured ? ' · Featured' : ''; ?> · <?php echo (int) $r->likes; ?> likes<?php echo $r->reports ? ' · ' . (int) $r->reports . ' reports' : ''; ?></span>
                    <div style="margin-top:8px;display:flex;flex-wrap:wrap;gap:4px;">
                        <?php
                        if ($r->status !== 'approved') echo $btn('approve', 'Approve', $r->id, 'button button-primary');
                        echo $btn('feature', $r->featured ? 'Unfeature' : 'Feature', $r->id);
                        if ($r->status !== 'hidden') echo $btn('hide', 'Hide', $r->id);
                        echo '<a class="button" href="' . esc_url($url) . '" download>Download</a> ';
                        echo $btn('delete', 'Delete', $r->id, 'button-link-delete');
                        if ($r->device_id !== '') echo $btn('ban', 'Ban poster', $r->id, 'button-link-delete');
                        ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}
