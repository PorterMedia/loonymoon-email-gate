<?php
/**
 * Fan presales in the app (THN-APP-BUILD.md Phase 3).
 *
 * The team adds a presale to a tour date in Fanloop › Presales: a window
 * (opens / closes), the ticket link, and either one shared code or a batch of
 * unique codes from the promoter. Signed-in fans tap "Get code" in the app:
 * POST /presales/{id}/claim gives them one code (one per fan per presale; a
 * unique code is never handed out twice). The app shows the code with a
 * countdown, Copy and Add to Wallet; when the window opens, Get tickets
 * copies the code and opens the ticket link (counted as a tap-through).
 *
 * Push: optionally a "Presales near me" push to fans in the show's cities when
 * the presale is saved, and a reminder to fans who claimed when it opens
 * (presale pushes skip the weekly limit). Stats: claims, codes left, code
 * views and ticket taps, by city.
 */

if (!defined('ABSPATH')) exit;

define('LMEG_PRESALE_DB_VERSION', '1');

function lmeg_presale_t($name) {
    global $wpdb;
    return $wpdb->prefix . 'lmeg_' . $name;
}

add_action('init', 'lmeg_presale_maybe_install', 1);
function lmeg_presale_maybe_install() {
    if (get_option('lmeg_presale_db_version') === LMEG_PRESALE_DB_VERSION) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE " . lmeg_presale_t('presales') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        show_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(120) NOT NULL DEFAULT 'Fan presale',
        starts_at DATETIME NOT NULL,
        ends_at DATETIME NOT NULL,
        ticket_url TEXT,
        code_mode VARCHAR(8) NOT NULL DEFAULT 'shared',
        shared_code VARCHAR(64) NOT NULL DEFAULT '',
        cities VARCHAR(255) NOT NULL DEFAULT '',
        remind TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY show_id (show_id)
    ) $c;");
    dbDelta("CREATE TABLE " . lmeg_presale_t('presale_codes') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        presale_id BIGINT UNSIGNED NOT NULL,
        code VARCHAR(64) NOT NULL,
        fan_id BIGINT UNSIGNED DEFAULT NULL,
        claimed_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY presale_code (presale_id, code),
        KEY presale_fan (presale_id, fan_id)
    ) $c;");
    dbDelta("CREATE TABLE " . lmeg_presale_t('presale_claims') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        presale_id BIGINT UNSIGNED NOT NULL,
        fan_id BIGINT UNSIGNED NOT NULL,
        code VARCHAR(64) NOT NULL,
        city VARCHAR(120) NOT NULL DEFAULT '',
        claimed_at DATETIME NOT NULL,
        viewed_at DATETIME DEFAULT NULL,
        clicked_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY presale_fan (presale_id, fan_id)
    ) $c;");
    update_option('lmeg_presale_db_version', LMEG_PRESALE_DB_VERSION);
}

/* ---------------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------------- */

function lmeg_presale_get($id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . lmeg_presale_t('presales') . " WHERE id = %d", (int) $id));
}

/** The presale for a show that matters now: open, else the next upcoming, else null. */
function lmeg_presale_for_show($show_id) {
    global $wpdb;
    $t = lmeg_presale_t('presales');
    $now = current_time('mysql');
    $open = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE show_id = %d AND starts_at <= %s AND ends_at > %s ORDER BY starts_at ASC LIMIT 1", (int) $show_id, $now, $now));
    if ($open) return $open;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE show_id = %d AND starts_at > %s ORDER BY starts_at ASC LIMIT 1", (int) $show_id, $now));
}

function lmeg_presale_codes_left($p) {
    if ($p->code_mode !== 'unique') return null;
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . lmeg_presale_t('presale_codes') . " WHERE presale_id = %d AND fan_id IS NULL", (int) $p->id));
}

function lmeg_presale_iso($mysql_local) {
    return gmdate('Y-m-d\TH:i:s\Z', strtotime(get_gmt_from_date($mysql_local)));
}

function lmeg_presale_state($p) {
    $now = current_time('mysql');
    if ($now >= $p->ends_at) return 'ended';
    if ($p->code_mode === 'unique' && lmeg_presale_codes_left($p) === 0) return 'gone';
    return $now >= $p->starts_at ? 'open' : 'upcoming';
}

function lmeg_presale_claim_row($presale_id, $fan_id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . lmeg_presale_t('presale_claims') . " WHERE presale_id = %d AND fan_id = %d", (int) $presale_id, (int) $fan_id));
}

/** Signed link to this fan's Wallet pass for a claimed code. */
function lmeg_presale_pass_url($presale_id, $fan_id) {
    $sig = hash_hmac('sha256', 'presale-pass|' . (int) $presale_id . '|' . (int) $fan_id, wp_salt('auth'));
    return add_query_arg(['f' => (int) $fan_id, 's' => $sig], rest_url('fanloop/v1/presales/' . (int) $presale_id . '/pass'));
}

/** The presale block a show carries in the app API. $fan: subscriber row or null. */
function lmeg_presale_json($p, $fan = null) {
    $state = lmeg_presale_state($p);
    $out = [
        'id'        => (int) $p->id,
        'state'     => $state,
        'title'     => (string) $p->title,
        'starts_at' => lmeg_presale_iso($p->starts_at),
        'ends_at'   => lmeg_presale_iso($p->ends_at),
        'claimed'   => false,
        'code'      => null,
        'wallet_url'=> null,
    ];
    if ($fan) {
        $c = lmeg_presale_claim_row($p->id, $fan->id);
        if ($c) {
            $out['claimed'] = true;
            $out['code'] = (string) $c->code;
            if (function_exists('lmeg_wallet_build_pkpass')) $out['wallet_url'] = lmeg_presale_pass_url($p->id, $fan->id);
        }
    }
    return $out;
}

/* ---------------------------------------------------------------------------
 * REST
 * ------------------------------------------------------------------------- */

// Who is asking, for any fanloop/v1 request (so show JSON can include "your code").
add_filter('rest_pre_dispatch', function ($result, $server, $request) {
    if (strpos($request->get_route(), '/fanloop/v1') === 0 && function_exists('lmeg_app_auth_fan')) {
        $GLOBALS['lmeg_app_fan'] = lmeg_app_auth_fan($request);
    }
    return $result;
}, 10, 3);

add_action('rest_api_init', function () {
    $ns = 'fanloop/v1';
    $open = '__return_true';
    register_rest_route($ns, '/presales/(?P<id>\d+)/claim', ['methods' => 'POST', 'callback' => 'lmeg_presale_rest_claim', 'permission_callback' => $open]);
    register_rest_route($ns, '/presales/(?P<id>\d+)/tickets', ['methods' => 'POST', 'callback' => 'lmeg_presale_rest_tickets', 'permission_callback' => $open]);
    register_rest_route($ns, '/presales/(?P<id>\d+)/pass', ['methods' => 'GET', 'callback' => 'lmeg_presale_rest_pass', 'permission_callback' => $open]);
});

function lmeg_presale_rest_claim(WP_REST_Request $req) {
    $fan = function_exists('lmeg_app_auth_fan') ? lmeg_app_auth_fan($req) : null;
    if (!$fan) return new WP_Error('auth', 'Sign in to get your presale code.', ['status' => 401]);
    $p = lmeg_presale_get((int) $req['id']);
    if (!$p) return new WP_Error('not_found', 'Presale not found.', ['status' => 404]);
    global $wpdb;
    $claims = lmeg_presale_t('presale_claims');
    $existing = lmeg_presale_claim_row($p->id, $fan->id);
    if (!$existing) {
        $state = lmeg_presale_state($p);
        if ($state === 'ended') return new WP_Error('ended', 'This presale has ended.', ['status' => 403]);
        if ($p->code_mode === 'unique') {
            // Atomic: take one unused code for this fan.
            $codes = lmeg_presale_t('presale_codes');
            $wpdb->query($wpdb->prepare("UPDATE $codes SET fan_id = %d, claimed_at = %s WHERE presale_id = %d AND fan_id IS NULL ORDER BY id ASC LIMIT 1", (int) $fan->id, current_time('mysql'), (int) $p->id));
            if (!$wpdb->rows_affected) return new WP_Error('gone', 'All the presale codes have been claimed.', ['status' => 409]);
            $code = (string) $wpdb->get_var($wpdb->prepare("SELECT code FROM $codes WHERE presale_id = %d AND fan_id = %d ORDER BY id DESC LIMIT 1", (int) $p->id, (int) $fan->id));
        } else {
            $code = (string) $p->shared_code;
        }
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $claims (presale_id, fan_id, code, city, claimed_at, viewed_at) VALUES (%d, %d, %s, %s, %s, %s)",
            (int) $p->id, (int) $fan->id, $code, (string) $fan->city, current_time('mysql'), current_time('mysql')
        ));
    } else {
        $wpdb->update($claims, ['viewed_at' => current_time('mysql')], ['id' => $existing->id]);
    }
    $show = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}lmeg_tour_dates WHERE id = %d", (int) $p->show_id));
    return rest_ensure_response(lmeg_presale_json($p, $fan) + ['ticket_url_set' => (bool) ($p->ticket_url ?: ($show->ticket_url ?? ''))]);
}

/** Records the tap-through and returns where to send the fan. */
function lmeg_presale_rest_tickets(WP_REST_Request $req) {
    $fan = function_exists('lmeg_app_auth_fan') ? lmeg_app_auth_fan($req) : null;
    $p = lmeg_presale_get((int) $req['id']);
    if (!$p) return new WP_Error('not_found', 'Presale not found.', ['status' => 404]);
    global $wpdb;
    if ($fan) {
        $wpdb->query($wpdb->prepare("UPDATE " . lmeg_presale_t('presale_claims') . " SET clicked_at = COALESCE(clicked_at, %s) WHERE presale_id = %d AND fan_id = %d", current_time('mysql'), (int) $p->id, (int) $fan->id));
    }
    $url = (string) $p->ticket_url;
    if ($url === '') $url = (string) $wpdb->get_var($wpdb->prepare("SELECT ticket_url FROM {$wpdb->prefix}lmeg_tour_dates WHERE id = %d", (int) $p->show_id));
    return rest_ensure_response(['url' => $url]);
}

/** The fan's presale code as an Apple Wallet event ticket. */
function lmeg_presale_rest_pass(WP_REST_Request $req) {
    $p = lmeg_presale_get((int) $req['id']);
    $fid = (int) $req->get_param('f');
    $sig = (string) $req->get_param('s');
    if (!$p || !hash_equals(hash_hmac('sha256', 'presale-pass|' . (int) $p->id . '|' . $fid, wp_salt('auth')), $sig)) {
        return new WP_Error('forbidden', 'Not found.', ['status' => 404]);
    }
    $claim = lmeg_presale_claim_row($p->id, $fid);
    if (!$claim || !function_exists('lmeg_wallet_pass_json')) return new WP_Error('not_found', 'Not found.', ['status' => 404]);
    global $wpdb;
    $show = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}lmeg_tour_dates WHERE id = %d", (int) $p->show_id));
    $pass = lmeg_wallet_pass_json(['serial' => 'presale-' . $p->id . '-' . $fid]);
    $base = $pass['storeCard'];
    unset($pass['storeCard']);
    $pass['description']  = ($p->title ?: 'Fan presale') . ' code';
    $pass['relevantDate'] = gmdate('Y-m-d\TH:i:sP', strtotime(get_gmt_from_date($p->starts_at)));
    $pass['expirationDate'] = gmdate('Y-m-d\TH:i:sP', strtotime(get_gmt_from_date($p->ends_at)));
    $pass['sharingProhibited'] = true;
    $pass['eventTicket'] = [
        'primaryFields'   => [['key' => 'code', 'label' => strtoupper($p->title ?: 'Presale code'), 'value' => (string) $claim->code]],
        'secondaryFields' => [['key' => 'show', 'label' => 'SHOW', 'value' => $show ? trim($show->venue . ', ' . $show->city) : '']],
        'auxiliaryFields' => [
            ['key' => 'opens', 'label' => 'OPENS', 'value' => lmeg_presale_iso($p->starts_at), 'dateStyle' => 'PKDateStyleMedium', 'timeStyle' => 'PKDateStyleShort'],
            ['key' => 'date', 'label' => 'SHOW DATE', 'value' => $show ? date_i18n('M j, Y', strtotime($show->show_date)) : ''],
        ],
        'backFields'      => array_merge(
            [['key' => 'how', 'label' => 'How to use it', 'value' => 'When the presale opens, tap Get tickets in the app. Your code is copied for you; paste it at checkout. One code per fan.']],
            $base['backFields'] ?? []
        ),
    ];
    $pass['barcodes'] = [['format' => 'PKBarcodeFormatQR', 'message' => (string) $claim->code, 'messageEncoding' => 'iso-8859-1', 'altText' => (string) $claim->code]];
    $built = lmeg_wallet_build_pkpass($pass);
    if (empty($built['bytes'])) return new WP_Error('wallet', 'Couldn’t build the pass.', ['status' => 500]);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.apple.pkpass');
    header('Content-Disposition: attachment; filename="presale-' . (int) $p->id . '.pkpass"');
    header('Cache-Control: no-store');
    echo $built['bytes'];
    exit;
}

/* ---------------------------------------------------------------------------
 * Reminder when the window opens
 * ------------------------------------------------------------------------- */

add_action('lmeg_presale_open', 'lmeg_presale_open_reminder');
function lmeg_presale_open_reminder($presale_id) {
    $p = lmeg_presale_get($presale_id);
    if (!$p || !$p->remind || !function_exists('lmeg_app_push_send')) return;
    global $wpdb;
    $fans = (array) $wpdb->get_col($wpdb->prepare("SELECT fan_id FROM " . lmeg_presale_t('presale_claims') . " WHERE presale_id = %d", (int) $p->id));
    if (!$fans) return;
    $show = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}lmeg_tour_dates WHERE id = %d", (int) $p->show_id));
    $wpdb->insert(lmeg_app_t('pushes'), [
        'title' => 'Presale is open', 'body' => 'Your code for ' . ($show ? $show->venue . ', ' . $show->city : 'the show') . ' works now. Tap to get tickets.',
        'url' => '/show/' . (int) $p->show_id, 'topic' => 'presales', 'status' => 'sending', 'created_at' => current_time('mysql'),
    ]);
    lmeg_app_push_send((int) $wpdb->insert_id, '', $fans);
}

function lmeg_presale_schedule($p) {
    wp_clear_scheduled_hook('lmeg_presale_open', [(int) $p->id]);
    $ts = strtotime(get_gmt_from_date($p->starts_at));
    if ($p->remind && $ts > time()) wp_schedule_single_event($ts, 'lmeg_presale_open', [(int) $p->id]);
}

/* ---------------------------------------------------------------------------
 * Admin — Fanloop › Presales
 * ------------------------------------------------------------------------- */

add_action('admin_menu', function () {
    add_submenu_page('lmeg', 'Presales', 'Presales', 'manage_options', 'lmeg-presales', 'lmeg_presale_admin_page');
}, 29);

function lmeg_presale_parse_codes($raw) {
    $codes = [];
    foreach (preg_split('/[\r\n,;\t]+/', (string) $raw) as $c) {
        $c = trim($c);
        if ($c !== '' && strlen($c) <= 64) $codes[$c] = true;
    }
    return array_keys($codes);
}

function lmeg_presale_admin_page() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $pt = lmeg_presale_t('presales');
    $ct = lmeg_presale_t('presale_codes');
    $cl = lmeg_presale_t('presale_claims');
    $notice = '';
    $err = '';
    $edit_id = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;

    if (!empty($_POST['lmeg_presale_action']) && check_admin_referer('lmeg_presale', 'lmeg_presale_nonce')) {
        $act = sanitize_key($_POST['lmeg_presale_action']);
        if ($act === 'save') {
            $id    = (int) ($_POST['presale_id'] ?? 0);
            $show  = (int) ($_POST['show_id'] ?? 0);
            $start = sanitize_text_field(wp_unslash($_POST['starts_at'] ?? ''));
            $end   = sanitize_text_field(wp_unslash($_POST['ends_at'] ?? ''));
            $mode  = ($_POST['code_mode'] ?? '') === 'unique' ? 'unique' : 'shared';
            $data  = [
                'show_id'     => $show,
                'title'       => mb_substr(sanitize_text_field(wp_unslash($_POST['title'] ?? 'Fan presale')), 0, 120) ?: 'Fan presale',
                'starts_at'   => $start ? str_replace('T', ' ', $start) . ':00' : '',
                'ends_at'     => $end ? str_replace('T', ' ', $end) . ':00' : '',
                'ticket_url'  => esc_url_raw(wp_unslash($_POST['ticket_url'] ?? '')),
                'code_mode'   => $mode,
                'shared_code' => mb_substr(trim(sanitize_text_field(wp_unslash($_POST['shared_code'] ?? ''))), 0, 64),
                'cities'      => mb_substr(sanitize_text_field(wp_unslash($_POST['cities'] ?? '')), 0, 255),
                'remind'      => !empty($_POST['remind']) ? 1 : 0,
            ];
            $codes = lmeg_presale_parse_codes(wp_unslash($_POST['codes'] ?? ''));
            if (!empty($_FILES['codes_file']['tmp_name']) && is_uploaded_file($_FILES['codes_file']['tmp_name'])) {
                $codes = array_values(array_unique(array_merge($codes, lmeg_presale_parse_codes(file_get_contents($_FILES['codes_file']['tmp_name'])))));
            }
            if (!$show) $err = 'Pick a show.';
            elseif (!$data['starts_at'] || !$data['ends_at'] || $data['ends_at'] <= $data['starts_at']) $err = 'Set when it opens and a close time after that.';
            elseif ($mode === 'shared' && $data['shared_code'] === '') $err = 'Enter the shared presale code.';
            elseif ($mode === 'unique' && !$id && !$codes) $err = 'Paste or upload the unique codes.';
            if (!$err) {
                if ($id) $wpdb->update($pt, $data, ['id' => $id]);
                else { $wpdb->insert($pt, $data + ['created_at' => current_time('mysql')]); $id = (int) $wpdb->insert_id; }
                $added = 0;
                foreach ($codes as $c) {
                    $added += (int) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $ct (presale_id, code) VALUES (%d, %s)", $id, $c));
                }
                $p = lmeg_presale_get($id);
                lmeg_presale_schedule($p);
                $notice = 'Presale saved.' . ($added ? " Added $added codes." : '') . ($p->remind ? ' Fans who claim a code get a push when it opens.' : '');
                if (!empty($_POST['notify_now']) && function_exists('lmeg_app_push_send')) {
                    $s = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}lmeg_tour_dates WHERE id = %d", $show));
                    $cities = $p->cities !== '' ? $p->cities : ($s->city ?? '');
                    $wpdb->insert(lmeg_app_t('pushes'), [
                        'title' => 'Fan presale · ' . ($s->city ?? ''),
                        'body'  => 'Get your code for ' . ($s->venue ?? 'the show') . ' in the app. Opens ' . date_i18n('D M j, g:i A', strtotime($p->starts_at)) . '.',
                        'url'   => '/show/' . $show, 'topic' => 'presales', 'city' => $cities, 'status' => 'sending', 'created_at' => current_time('mysql'),
                    ]);
                    $r = lmeg_app_push_send((int) $wpdb->insert_id);
                    $notice .= sprintf(' Push sent to %d fans in %s.', (int) ($r['sent'] ?? 0), $cities);
                }
                $edit_id = 0;
            }
        } elseif ($act === 'delete') {
            $id = (int) ($_POST['presale_id'] ?? 0);
            wp_clear_scheduled_hook('lmeg_presale_open', [$id]);
            $wpdb->delete($pt, ['id' => $id]);
            $wpdb->delete($ct, ['presale_id' => $id]);
            $wpdb->delete($cl, ['presale_id' => $id]);
            $notice = 'Presale deleted, with its codes and claims.';
        }
    }

    $shows = (array) $wpdb->get_results("SELECT * FROM {$wpdb->prefix}lmeg_tour_dates ORDER BY show_date DESC LIMIT 60");
    $show_by_id = [];
    foreach ($shows as $s) $show_by_id[(int) $s->id] = $s;
    $presales = (array) $wpdb->get_results("SELECT * FROM $pt ORDER BY starts_at DESC LIMIT 50");
    $edit = $edit_id ? lmeg_presale_get($edit_id) : null;
    $fmt = function ($m) { return $m ? str_replace(' ', 'T', substr($m, 0, 16)) : ''; };
    $state_label = ['upcoming' => 'Not open yet', 'open' => 'Open', 'ended' => 'Ended', 'gone' => 'All codes claimed'];
    ?>
    <div class="wrap">
        <h1>Presales</h1>
        <p style="max-width:760px;">Give app fans presale codes for a show. Signed-in fans tap Get code in the app and get one code each: the shared code, or one of your unique codes (never handed out twice). When it opens, Get tickets copies their code and opens the ticket link.</p>
        <?php if ($notice) echo '<div class="notice notice-success"><p>' . esc_html($notice) . '</p></div>'; ?>
        <?php if ($err) echo '<div class="notice notice-error"><p>' . esc_html($err) . '</p></div>'; ?>

        <?php if ($presales) : ?>
        <table class="widefat striped" style="max-width:1100px;margin:16px 0 28px;">
            <thead><tr><th>Show</th><th>Window</th><th>Status</th><th>Claimed</th><th>Viewed · Tapped tickets</th><th>Top cities</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($presales as $p) :
                $s = $show_by_id[(int) $p->show_id] ?? null;
                $claims = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $cl WHERE presale_id = %d", $p->id));
                $viewed = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $cl WHERE presale_id = %d AND viewed_at IS NOT NULL", $p->id));
                $tapped = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $cl WHERE presale_id = %d AND clicked_at IS NOT NULL", $p->id));
                $left = lmeg_presale_codes_left($p);
                $cities = (array) $wpdb->get_results($wpdb->prepare("SELECT IF(city = '', 'No city', city) c, COUNT(*) n, SUM(clicked_at IS NOT NULL) t FROM $cl WHERE presale_id = %d GROUP BY c ORDER BY n DESC LIMIT 4", $p->id));
            ?>
                <tr>
                    <td><strong><?php echo esc_html($s ? $s->venue . ', ' . $s->city : '#' . $p->show_id); ?></strong><br><span style="color:#50575e;"><?php echo esc_html($p->title . ($s ? ' · ' . date_i18n('M j, Y', strtotime($s->show_date)) : '')); ?></span></td>
                    <td><?php echo esc_html(date_i18n('M j, g:i A', strtotime($p->starts_at)) . ' → ' . date_i18n('M j, g:i A', strtotime($p->ends_at))); ?></td>
                    <td><?php echo esc_html($state_label[lmeg_presale_state($p)] ?? ''); ?></td>
                    <td><?php echo (int) $claims; ?><?php echo $left !== null ? '<br><span style="color:#50575e;">' . (int) $left . ' codes left</span>' : ''; ?></td>
                    <td><?php echo (int) $viewed . ' · ' . (int) $tapped; ?></td>
                    <td><?php echo esc_html(implode(', ', array_map(function ($c) { return $c->c . ' ' . $c->n . ($c->t ? ' (' . $c->t . ' tapped)' : ''); }, $cities)) ?: '—'); ?></td>
                    <td style="white-space:nowrap;">
                        <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=lmeg-presales&edit=' . (int) $p->id)); ?>">Edit</a>
                        <form method="post" style="display:inline" onsubmit="return confirm('Delete this presale, its codes and its claims?');"><?php wp_nonce_field('lmeg_presale', 'lmeg_presale_nonce'); ?><input type="hidden" name="lmeg_presale_action" value="delete"><input type="hidden" name="presale_id" value="<?php echo (int) $p->id; ?>"><button class="button-link-delete" style="margin-left:6px;">Delete</button></form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <h2><?php echo $edit ? 'Edit presale' : 'Add a presale'; ?></h2>
        <form method="post" enctype="multipart/form-data" style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 20px;max-width:800px;">
            <?php wp_nonce_field('lmeg_presale', 'lmeg_presale_nonce'); ?>
            <input type="hidden" name="lmeg_presale_action" value="save">
            <input type="hidden" name="presale_id" value="<?php echo (int) ($edit->id ?? 0); ?>">
            <table class="form-table" role="presentation">
                <tr><th><label for="lmeg-ps-show">Show</label></th><td><select id="lmeg-ps-show" name="show_id" required><option value="">Choose…</option><?php foreach ($shows as $s) echo '<option value="' . (int) $s->id . '" ' . selected((int) ($edit->show_id ?? 0), (int) $s->id, false) . '>' . esc_html(date_i18n('M j, Y', strtotime($s->show_date)) . ' · ' . $s->venue . ', ' . $s->city) . '</option>'; ?></select></td></tr>
                <tr><th><label for="lmeg-ps-title">Name</label></th><td><input id="lmeg-ps-title" name="title" class="regular-text" value="<?php echo esc_attr($edit->title ?? 'Fan presale'); ?>"></td></tr>
                <tr><th><label for="lmeg-ps-start">Opens</label></th><td><input id="lmeg-ps-start" type="datetime-local" name="starts_at" required value="<?php echo esc_attr($fmt($edit->starts_at ?? '')); ?>"></td></tr>
                <tr><th><label for="lmeg-ps-end">Closes</label></th><td><input id="lmeg-ps-end" type="datetime-local" name="ends_at" required value="<?php echo esc_attr($fmt($edit->ends_at ?? '')); ?>"><p class="description">Times are <?php echo esc_html(wp_timezone_string()); ?>.</p></td></tr>
                <tr><th><label for="lmeg-ps-url">Ticket link</label></th><td><input id="lmeg-ps-url" name="ticket_url" class="large-text" value="<?php echo esc_attr($edit->ticket_url ?? ''); ?>" placeholder="https://www.ticketmaster.ca/event/…"><p class="description">The presale page. Leave empty to use the show's ticket link.</p></td></tr>
                <tr><th>Codes</th><td>
                    <label><input type="radio" name="code_mode" value="shared" <?php checked(($edit->code_mode ?? 'shared'), 'shared'); ?>> One shared code</label>
                    <input name="shared_code" value="<?php echo esc_attr($edit->shared_code ?? ''); ?>" placeholder="e.g. HALLUCI" style="margin-left:8px;width:180px;"><br><br>
                    <label><input type="radio" name="code_mode" value="unique" <?php checked(($edit->code_mode ?? ''), 'unique'); ?>> Unique codes from the promoter, one per fan</label>
                    <textarea name="codes" rows="5" class="large-text code" placeholder="One code per line (or comma-separated)" style="margin-top:6px;"></textarea>
                    <input type="file" name="codes_file" accept=".csv,.txt">
                    <?php if ($edit && $edit->code_mode === 'unique') echo '<p class="description">' . (int) lmeg_presale_codes_left($edit) . ' unused codes. Anything you add here is added to them.</p>'; ?>
                </td></tr>
                <tr><th><label for="lmeg-ps-cities">Fans to tell</label></th><td>
                    <input id="lmeg-ps-cities" name="cities" class="regular-text" value="<?php echo esc_attr($edit->cities ?? ''); ?>" placeholder="Toronto, Hamilton, Mississauga">
                    <p class="description">Cities (comma-separated) whose fans hear about it. Leave empty for the show's city.</p>
                    <label><input type="checkbox" name="notify_now" value="1"> Send a “Presales near me” push to those fans now</label><br>
                    <label><input type="checkbox" name="remind" value="1" <?php checked((int) ($edit->remind ?? 1), 1); ?>> Remind fans who claimed a code when it opens</label>
                </td></tr>
            </table>
            <?php submit_button($edit ? 'Save presale' : 'Add presale', 'primary', 'submit', false); ?>
        </form>
    </div>
    <?php
}
