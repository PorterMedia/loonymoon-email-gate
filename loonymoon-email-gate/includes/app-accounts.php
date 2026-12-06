<?php
/**
 * Fan app accounts, devices, topics and push (THN-APP-BUILD.md Phase 2).
 *
 * Sign-in is a 6-digit code sent by email (Brevo) or text (Twilio), or Sign in
 * with Apple. A verified fan is a row in the normal Fanloop subscribers table
 * (source "app", CASL consent recorded), so the app list and the website list
 * are one list. The app keeps a bearer token (only its hash is stored).
 *
 * Devices: every install registers its Expo push token (signed in or not) with
 * the topics it wants. Fanloop › Push sends to a topic, optionally a city, now
 * or scheduled, with a deep link; at most 3 pushes a week per device except
 * presale reminders.
 *
 * App Review: Fanloop › Push › settings holds a review login (an email and a
 * fixed code) so Apple and Google can sign in without a real inbox.
 */

if (!defined('ABSPATH')) exit;

define('LMEG_APP_ACC_DB_VERSION', '1');
define('LMEG_APP_TOPICS', ['music' => 'New music', 'presales' => 'Presales near me', 'merch' => 'Merch drops', 'moments' => 'Moments from shows I went to', 'news' => 'Band news']);
define('LMEG_APP_PUSH_WEEKLY_CAP', 3);

function lmeg_app_t($name) {
    global $wpdb;
    return $wpdb->prefix . 'lmeg_app_' . $name;
}

add_action('init', 'lmeg_app_acc_maybe_install', 1);
function lmeg_app_acc_maybe_install() {
    if (get_option('lmeg_app_acc_db_version') === LMEG_APP_ACC_DB_VERSION) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE " . lmeg_app_t('tokens') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        fan_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        device_id VARCHAR(64) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        last_used_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY token_hash (token_hash),
        KEY fan_id (fan_id)
    ) $c;");
    dbDelta("CREATE TABLE " . lmeg_app_t('devices') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        device_id VARCHAR(64) NOT NULL,
        fan_id BIGINT UNSIGNED DEFAULT NULL,
        expo_token VARCHAR(200) NOT NULL DEFAULT '',
        platform VARCHAR(10) NOT NULL DEFAULT '',
        topics VARCHAR(255) NOT NULL DEFAULT '',
        push_enabled TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY device_id (device_id),
        KEY fan_id (fan_id)
    ) $c;");
    dbDelta("CREATE TABLE " . lmeg_app_t('pushes') . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(80) NOT NULL DEFAULT '',
        body VARCHAR(200) NOT NULL DEFAULT '',
        url VARCHAR(190) NOT NULL DEFAULT '/',
        topic VARCHAR(20) NOT NULL DEFAULT 'news',
        city VARCHAR(120) NOT NULL DEFAULT '',
        status VARCHAR(12) NOT NULL DEFAULT 'draft',
        scheduled_at DATETIME DEFAULT NULL,
        sent_at DATETIME DEFAULT NULL,
        sent INT UNSIGNED NOT NULL DEFAULT 0,
        skipped INT UNSIGNED NOT NULL DEFAULT 0,
        failed INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY status (status)
    ) $c;");
    dbDelta("CREATE TABLE " . lmeg_app_t('push_log') . " (
        push_id BIGINT UNSIGNED NOT NULL,
        device_id VARCHAR(64) NOT NULL,
        sent_at DATETIME NOT NULL,
        PRIMARY KEY  (push_id, device_id),
        KEY device_sent (device_id, sent_at)
    ) $c;");
    update_option('lmeg_app_acc_db_version', LMEG_APP_ACC_DB_VERSION);
}

/* ---------------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------------- */

function lmeg_app_err($code, $msg, $status = 400) {
    return new WP_Error($code, $msg, ['status' => $status]);
}

function lmeg_app_device_header(WP_REST_Request $req) {
    $d = (string) $req->get_header('x_fanloop_device');
    return preg_match('/^[A-Za-z0-9-]{8,64}$/', $d) ? $d : '';
}

/** The signed-in fan (subscriber row) from the Authorization header, or null. */
function lmeg_app_auth_fan(WP_REST_Request $req) {
    $h = (string) $req->get_header('authorization');
    if (!preg_match('/^Bearer\s+([A-Za-z0-9]{40,80})$/', $h, $m)) return null;
    global $wpdb;
    $t = lmeg_app_t('tokens');
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE token_hash = %s", hash('sha256', $m[1])));
    if (!$row) return null;
    $fan = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}" . LMEG_TABLE . " WHERE id = %d", (int) $row->fan_id));
    if (!$fan) return null;
    if (!$row->last_used_at || strtotime($row->last_used_at) < time() - HOUR_IN_SECONDS) {
        $wpdb->update($t, ['last_used_at' => current_time('mysql')], ['id' => $row->id]);
    }
    return $fan;
}

function lmeg_app_norm_email($e) {
    $e = strtolower(trim((string) $e));
    return is_email($e) ? $e : '';
}

/** Loose E.164: keeps a leading +, assumes +1 for 10-digit North American numbers. */
function lmeg_app_norm_phone($p) {
    $p = trim((string) $p);
    $plus = strpos($p, '+') === 0;
    $d = preg_replace('/\D/', '', $p);
    if ($plus && strlen($d) >= 8 && strlen($d) <= 15) return '+' . $d;
    if (strlen($d) === 10) return '+1' . $d;
    if (strlen($d) === 11 && $d[0] === '1') return '+' . $d;
    return '';
}

function lmeg_app_settings_get() {
    $s = get_option('lmeg_app_auth_settings', []);
    return is_array($s) ? $s : [];
}

function lmeg_app_topics_parse($raw) {
    $t = json_decode((string) $raw, true);
    if (!is_array($t)) $t = array_keys(LMEG_APP_TOPICS); // default: everything on
    return array_values(array_intersect(array_keys(LMEG_APP_TOPICS), $t));
}

/** Find or create the Fanloop subscriber for a verified email/phone. */
function lmeg_app_fan_upsert($type, $value, $consent) {
    global $wpdb;
    $tbl = $wpdb->prefix . LMEG_TABLE;
    $col = $type === 'email' ? 'email' : 'phone';
    $fan = $wpdb->get_row($wpdb->prepare("SELECT * FROM $tbl WHERE $col = %s ORDER BY id ASC LIMIT 1", $value));
    $now = current_time('mysql');
    if ($fan) {
        $upd = ['confirmed_at' => $fan->confirmed_at ?: $now];
        if ($consent && $fan->unsubscribed_at) $upd['unsubscribed_at'] = null; // re-consented in the app
        $wpdb->update($tbl, $upd, ['id' => $fan->id]);
    } else {
        $wpdb->insert($tbl, [
            'contact_type' => $type === 'email' ? 'email' : 'sms',
            $col           => $value,
            'ip'           => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            'user_agent'   => 'Fan app',
            'referrer'     => 'app',
            'confirmed_at' => $now,
            'created_at'   => $now,
            // No marketing consent = signed up for the app only: keep them out of broadcasts.
            'unsubscribed_at' => $consent ? null : $now,
        ]);
        $fan = $wpdb->get_row($wpdb->prepare("SELECT * FROM $tbl WHERE id = %d", (int) $wpdb->insert_id));
        if ($fan && function_exists('lmeg_apply_auto_tags')) lmeg_apply_auto_tags($fan);
    }
    // CASL: record how and when consent was given.
    $log = (array) get_option('lmeg_app_consent_log', []);
    if ($consent && $fan) {
        $log[(int) $fan->id] = ['at' => gmdate('c'), 'how' => 'app sign-in (' . $type . ')', 'text' => lmeg_app_consent_text()];
        update_option('lmeg_app_consent_log', $log, false);
    }
    return $fan;
}

function lmeg_app_consent_text() {
    $artist = function_exists('lmeg_artist') ? lmeg_artist() : get_bloginfo('name');
    return "Send me news, presales and drops from $artist by email or text. I can unsubscribe any time.";
}

/** Issue a token for a fan on this device; link the device's earlier activity to them. */
function lmeg_app_issue_token($fan, $device) {
    global $wpdb;
    $raw = wp_generate_password(56, false, false);
    $wpdb->insert(lmeg_app_t('tokens'), [
        'fan_id' => (int) $fan->id, 'token_hash' => hash('sha256', $raw), 'device_id' => $device,
        'created_at' => current_time('mysql'), 'last_used_at' => current_time('mysql'),
    ]);
    if ($device !== '') {
        $wpdb->update(lmeg_app_t('devices'), ['fan_id' => (int) $fan->id, 'updated_at' => current_time('mysql')], ['device_id' => $device]);
        if (function_exists('lmeg_moments_t')) {
            foreach (['moments', 'checkins'] as $tb) {
                $wpdb->query($wpdb->prepare("UPDATE " . lmeg_moments_t($tb) . " SET fan_id = %d WHERE device_id = %s AND fan_id IS NULL", (int) $fan->id, $device));
            }
        }
    }
    return $raw;
}

function lmeg_app_me_json($fan, $device = '') {
    global $wpdb;
    $topics = array_keys(LMEG_APP_TOPICS);
    if ($device !== '') {
        $raw = $wpdb->get_var($wpdb->prepare("SELECT topics FROM " . lmeg_app_t('devices') . " WHERE device_id = %s", $device));
        if ($raw !== null) $topics = lmeg_app_topics_parse($raw);
    }
    $checkins = $posted = 0;
    if (function_exists('lmeg_moments_t')) {
        $checkins = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . lmeg_moments_t('checkins') . " WHERE fan_id = %d", (int) $fan->id));
        $posted   = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . lmeg_moments_t('moments') . " WHERE fan_id = %d", (int) $fan->id));
    }
    return [
        'id'         => (int) $fan->id,
        'name'       => (string) $fan->first_name,
        'email'      => (string) $fan->email,
        'phone'      => (string) $fan->phone,
        'city'       => (string) $fan->city,
        'news_opt_in'=> empty($fan->unsubscribed_at),
        'topics'     => $topics,
        'all_topics' => array_map(function ($k, $v) { return ['key' => $k, 'label' => $v]; }, array_keys(LMEG_APP_TOPICS), array_values(LMEG_APP_TOPICS)),
        'checkins'   => $checkins,
        'moments'    => $posted,
        'member_since' => substr((string) $fan->created_at, 0, 10),
    ];
}

/* ---------------------------------------------------------------------------
 * REST: auth
 * ------------------------------------------------------------------------- */

add_action('rest_api_init', function () {
    $ns = 'fanloop/v1';
    $open = '__return_true';
    register_rest_route($ns, '/auth/start', ['methods' => 'POST', 'callback' => 'lmeg_app_rest_auth_start', 'permission_callback' => $open]);
    register_rest_route($ns, '/auth/verify', ['methods' => 'POST', 'callback' => 'lmeg_app_rest_auth_verify', 'permission_callback' => $open]);
    register_rest_route($ns, '/auth/apple', ['methods' => 'POST', 'callback' => 'lmeg_app_rest_auth_apple', 'permission_callback' => $open]);
    register_rest_route($ns, '/auth/logout', ['methods' => 'POST', 'callback' => 'lmeg_app_rest_auth_logout', 'permission_callback' => $open]);
    register_rest_route($ns, '/me', [
        ['methods' => 'GET', 'callback' => 'lmeg_app_rest_me', 'permission_callback' => $open],
        ['methods' => 'PATCH', 'callback' => 'lmeg_app_rest_me_update', 'permission_callback' => $open],
        ['methods' => 'DELETE', 'callback' => 'lmeg_app_rest_me_delete', 'permission_callback' => $open],
    ]);
    register_rest_route($ns, '/devices', ['methods' => 'POST', 'callback' => 'lmeg_app_rest_device', 'permission_callback' => $open]);
});

/** Which identifier a request is about: ['email', 'a@b.c'] or ['phone', '+1416...'] or null. */
function lmeg_app_ident(WP_REST_Request $req) {
    if ($req->get_param('email')) {
        $e = lmeg_app_norm_email($req->get_param('email'));
        return $e ? ['email', $e] : null;
    }
    if ($req->get_param('phone')) {
        $p = lmeg_app_norm_phone($req->get_param('phone'));
        return $p ? ['phone', $p] : null;
    }
    return null;
}

function lmeg_app_is_review_login($type, $value) {
    $s = lmeg_app_settings_get();
    $rev = strtolower(trim((string) ($s['review_email'] ?? '')));
    return $type === 'email' && $rev !== '' && $value === $rev && !empty($s['review_code']);
}

function lmeg_app_rest_auth_start(WP_REST_Request $req) {
    $id = lmeg_app_ident($req);
    if (!$id) return lmeg_app_err('ident', 'Enter a valid email or mobile number.');
    list($type, $value) = $id;
    $key = 'lmeg_app_otp_' . md5($type . '|' . $value);

    if (get_transient($key . '_rl')) return lmeg_app_err('wait', 'A code was just sent. Wait a moment before asking again.', 429);
    // Per-IP ceiling: 10 code requests an hour.
    $ipk = 'lmeg_app_otp_ip_' . md5((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $n = (int) get_transient($ipk);
    if ($n >= 10) return lmeg_app_err('rate', 'Too many attempts. Try again later.', 429);
    set_transient($ipk, $n + 1, HOUR_IN_SECONDS);
    set_transient($key . '_rl', 1, 30);

    $artist = function_exists('lmeg_artist') ? lmeg_artist() : get_bloginfo('name');
    if (lmeg_app_is_review_login($type, $value)) {
        $code = (string) lmeg_app_settings_get()['review_code'];
    } else {
        $code = (string) random_int(100000, 999999);
        if ($type === 'email') {
            $sent = function_exists('lmeg_email_send')
                ? lmeg_email_send($value, "Your $artist app code: $code", "Your sign-in code for the $artist app is $code. It works for 10 minutes. If you didn't ask for it, you can ignore this email.")
                : new WP_Error('no_email', 'Email is not set up.');
        } else {
            $sent = function_exists('lmeg_twilio_send')
                ? lmeg_twilio_send($value, "$artist app code: $code (works for 10 minutes)")
                : new WP_Error('no_sms', 'Text messages are not set up.');
        }
        if (is_wp_error($sent)) {
            return lmeg_app_err('send', $type === 'email' ? 'We couldn’t send the email right now. Try a mobile number, or try again later.' : 'We couldn’t send the text right now. Try your email, or try again later.', 503);
        }
    }
    set_transient($key, ['hash' => hash_hmac('sha256', $code, wp_salt('auth')), 'tries' => 0, 'consent' => (bool) $req->get_param('consent')], 10 * MINUTE_IN_SECONDS);
    return rest_ensure_response(['sent' => true, 'to' => $type === 'email' ? $value : substr($value, 0, -4) . '••••']);
}

function lmeg_app_rest_auth_verify(WP_REST_Request $req) {
    $id = lmeg_app_ident($req);
    if (!$id) return lmeg_app_err('ident', 'Enter a valid email or mobile number.');
    list($type, $value) = $id;
    $key = 'lmeg_app_otp_' . md5($type . '|' . $value);
    $otp = get_transient($key);
    if (!is_array($otp)) return lmeg_app_err('expired', 'That code has expired. Ask for a new one.', 403);
    $code = preg_replace('/\D/', '', (string) $req->get_param('code'));
    if (!hash_equals($otp['hash'], hash_hmac('sha256', $code, wp_salt('auth')))) {
        $otp['tries']++;
        if ($otp['tries'] >= 5) {
            delete_transient($key);
            return lmeg_app_err('locked', 'Too many wrong codes. Ask for a new one.', 403);
        }
        set_transient($key, $otp, 10 * MINUTE_IN_SECONDS);
        return lmeg_app_err('bad_code', 'That code isn’t right. Check it and try again.', 403);
    }
    delete_transient($key);
    $consent = $otp['consent'] || (bool) $req->get_param('consent');
    $fan = lmeg_app_fan_upsert($type, $value, $consent);
    if (!$fan) return lmeg_app_err('fan', 'Couldn’t create your account. Try again.', 500);
    $device = lmeg_app_device_header($req);
    $token  = lmeg_app_issue_token($fan, $device);
    return rest_ensure_response(['token' => $token, 'fan' => lmeg_app_me_json($fan, $device)]);
}

/* --- Sign in with Apple: verify the identity token (RS256 JWT) against Apple's keys. --- */

function lmeg_app_b64url($s) {
    return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
}

function lmeg_app_der_len($n) {
    if ($n < 128) return chr($n);
    $b = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($b)) . $b;
}

/** PEM public key from an RSA JWK (n, e). */
function lmeg_app_jwk_pem($n, $e) {
    $mod = lmeg_app_b64url($n);
    $exp = lmeg_app_b64url($e);
    if (ord($mod[0]) > 0x7f) $mod = "\0" . $mod;
    $int = function ($x) { return "\x02" . lmeg_app_der_len(strlen($x)) . $x; };
    $rsa = $int($mod) . $int($exp);
    $rsa = "\x30" . lmeg_app_der_len(strlen($rsa)) . $rsa;
    $bit = "\x03" . lmeg_app_der_len(strlen($rsa) + 1) . "\0" . $rsa;
    $alg = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $spki = "\x30" . lmeg_app_der_len(strlen($alg . $bit)) . $alg . $bit;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function lmeg_app_apple_claims($jwt) {
    $parts = explode('.', (string) $jwt);
    if (count($parts) !== 3) return null;
    $head = json_decode(lmeg_app_b64url($parts[0]), true);
    $body = json_decode(lmeg_app_b64url($parts[1]), true);
    if (!is_array($head) || !is_array($body) || ($head['alg'] ?? '') !== 'RS256') return null;
    $keys = get_transient('lmeg_app_apple_jwks');
    if (!$keys) {
        $r = wp_remote_get('https://appleid.apple.com/auth/keys', ['timeout' => 8]);
        $keys = json_decode((string) wp_remote_retrieve_body($r), true)['keys'] ?? [];
        if ($keys) set_transient('lmeg_app_apple_jwks', $keys, 6 * HOUR_IN_SECONDS);
    }
    foreach ((array) $keys as $k) {
        if (($k['kid'] ?? '') !== ($head['kid'] ?? '-')) continue;
        $ok = openssl_verify($parts[0] . '.' . $parts[1], lmeg_app_b64url($parts[2]), lmeg_app_jwk_pem($k['n'], $k['e']), OPENSSL_ALGO_SHA256);
        if ($ok !== 1) return null;
        $aud = (array) ($body['aud'] ?? []);
        $allowed = array_filter(array_map('trim', explode(',', (string) (lmeg_app_settings_get()['apple_audiences'] ?? 'com.portermedia.thn,host.exp.Exponent'))));
        if (($body['iss'] ?? '') !== 'https://appleid.apple.com' || (int) ($body['exp'] ?? 0) < time() || !array_intersect($aud, $allowed)) return null;
        return $body;
    }
    return null;
}

function lmeg_app_rest_auth_apple(WP_REST_Request $req) {
    $claims = lmeg_app_apple_claims($req->get_param('identityToken'));
    if (!$claims || empty($claims['sub'])) return lmeg_app_err('apple', 'Sign in with Apple didn’t go through. Try again.', 403);
    $map = (array) get_option('lmeg_app_apple_subs', []);
    global $wpdb;
    $tbl = $wpdb->prefix . LMEG_TABLE;
    $fan = !empty($map[$claims['sub']]) ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $tbl WHERE id = %d", (int) $map[$claims['sub']])) : null;
    if (!$fan) {
        $email = lmeg_app_norm_email($claims['email'] ?? $req->get_param('email'));
        if (!$email) return lmeg_app_err('apple_email', 'Apple didn’t share an email. Sign in with your email instead.', 403);
        $fan = lmeg_app_fan_upsert('email', $email, (bool) $req->get_param('consent'));
        if (!$fan) return lmeg_app_err('fan', 'Couldn’t create your account. Try again.', 500);
        $map[$claims['sub']] = (int) $fan->id;
        update_option('lmeg_app_apple_subs', $map, false);
    }
    $name = trim((string) $req->get_param('name'));
    if ($name !== '' && empty($fan->first_name)) {
        $wpdb->update($tbl, ['first_name' => mb_substr($name, 0, 80)], ['id' => $fan->id]);
        $fan->first_name = mb_substr($name, 0, 80);
    }
    $device = lmeg_app_device_header($req);
    return rest_ensure_response(['token' => lmeg_app_issue_token($fan, $device), 'fan' => lmeg_app_me_json($fan, $device)]);
}

function lmeg_app_rest_auth_logout(WP_REST_Request $req) {
    $h = (string) $req->get_header('authorization');
    if (preg_match('/^Bearer\s+([A-Za-z0-9]{40,80})$/', $h, $m)) {
        global $wpdb;
        $wpdb->delete(lmeg_app_t('tokens'), ['token_hash' => hash('sha256', $m[1])]);
    }
    $device = lmeg_app_device_header($req);
    if ($device !== '') {
        global $wpdb;
        $wpdb->update(lmeg_app_t('devices'), ['fan_id' => null], ['device_id' => $device]);
    }
    return rest_ensure_response(['signed_out' => true]);
}

/* ---------------------------------------------------------------------------
 * REST: me + devices
 * ------------------------------------------------------------------------- */

function lmeg_app_rest_me(WP_REST_Request $req) {
    $fan = lmeg_app_auth_fan($req);
    if (!$fan) return lmeg_app_err('auth', 'Sign in first.', 401);
    $res = rest_ensure_response(lmeg_app_me_json($fan, lmeg_app_device_header($req)));
    $res->header('Cache-Control', 'no-store');
    return $res;
}

function lmeg_app_rest_me_update(WP_REST_Request $req) {
    $fan = lmeg_app_auth_fan($req);
    if (!$fan) return lmeg_app_err('auth', 'Sign in first.', 401);
    global $wpdb;
    $tbl = $wpdb->prefix . LMEG_TABLE;
    $upd = [];
    if ($req->has_param('name')) $upd['first_name'] = mb_substr(sanitize_text_field((string) $req->get_param('name')), 0, 80);
    if ($req->has_param('city')) $upd['city'] = mb_substr(sanitize_text_field((string) $req->get_param('city')), 0, 120);
    if ($req->has_param('news_opt_in')) $upd['unsubscribed_at'] = $req->get_param('news_opt_in') ? null : current_time('mysql');
    if ($upd) $wpdb->update($tbl, $upd, ['id' => $fan->id]);
    if ($req->has_param('topics')) {
        $topics = array_values(array_intersect(array_keys(LMEG_APP_TOPICS), (array) $req->get_param('topics')));
        $device = lmeg_app_device_header($req);
        $json = wp_json_encode($topics);
        // Topics follow the fan to all their devices.
        $wpdb->update(lmeg_app_t('devices'), ['topics' => $json, 'updated_at' => current_time('mysql')], ['fan_id' => (int) $fan->id]);
        if ($device !== '') {
            // This install may not have registered for push yet: keep a row so its topics stick.
            $wpdb->query($wpdb->prepare(
                "INSERT INTO " . lmeg_app_t('devices') . " (device_id, fan_id, topics, created_at, updated_at) VALUES (%s, %d, %s, %s, %s)
                 ON DUPLICATE KEY UPDATE fan_id = VALUES(fan_id), topics = VALUES(topics), updated_at = VALUES(updated_at)",
                $device, (int) $fan->id, $json, current_time('mysql'), current_time('mysql')
            ));
        }
    }
    $fan = $wpdb->get_row($wpdb->prepare("SELECT * FROM $tbl WHERE id = %d", (int) $fan->id));
    return rest_ensure_response(lmeg_app_me_json($fan, lmeg_app_device_header($req)));
}

/** Delete the account and its data (App Store / Play requirement). */
function lmeg_app_rest_me_delete(WP_REST_Request $req) {
    $fan = lmeg_app_auth_fan($req);
    if (!$fan) return lmeg_app_err('auth', 'Sign in first.', 401);
    global $wpdb;
    $fid = (int) $fan->id;
    if (function_exists('lmeg_moments_t')) {
        foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT * FROM " . lmeg_moments_t('moments') . " WHERE fan_id = %d", $fid)) as $m) {
            if (function_exists('lmeg_moments_path')) @unlink(lmeg_moments_path($m));
        }
        $wpdb->delete(lmeg_moments_t('moments'), ['fan_id' => $fid]);
        $wpdb->delete(lmeg_moments_t('checkins'), ['fan_id' => $fid]);
    }
    $wpdb->delete(lmeg_app_t('tokens'), ['fan_id' => $fid]);
    $wpdb->update(lmeg_app_t('devices'), ['fan_id' => null, 'expo_token' => ''], ['fan_id' => $fid]);
    $wpdb->delete($wpdb->prefix . LMEG_TABLE, ['id' => $fid]);
    $map = (array) get_option('lmeg_app_apple_subs', []);
    $map = array_filter($map, function ($v) use ($fid) { return (int) $v !== $fid; });
    update_option('lmeg_app_apple_subs', $map, false);
    $log = (array) get_option('lmeg_app_consent_log', []);
    unset($log[$fid]);
    update_option('lmeg_app_consent_log', $log, false);
    do_action('lmeg_app_fan_deleted', $fid);
    return rest_ensure_response(['deleted' => true]);
}

/** Register or update this install's push token and topics. Works signed out too. */
function lmeg_app_rest_device(WP_REST_Request $req) {
    $device = lmeg_app_device_header($req);
    if ($device === '') return lmeg_app_err('device', 'Missing install id.');
    $token = trim((string) $req->get_param('expo_token'));
    if ($token !== '' && !preg_match('/^(Exponent|Expo)PushToken\[[A-Za-z0-9_-]+\]$/', $token)) return lmeg_app_err('token', 'Not an Expo push token.');
    $fan = lmeg_app_auth_fan($req);
    global $wpdb;
    $t = lmeg_app_t('devices');
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE device_id = %s", $device));
    $data = [
        'platform'     => in_array($req->get_param('platform'), ['ios', 'android'], true) ? $req->get_param('platform') : '',
        'push_enabled' => $req->has_param('push_enabled') ? ($req->get_param('push_enabled') ? 1 : 0) : 1,
        'updated_at'   => current_time('mysql'),
    ];
    if ($token !== '') $data['expo_token'] = $token;
    if ($fan) $data['fan_id'] = (int) $fan->id;
    if ($req->has_param('topics')) $data['topics'] = wp_json_encode(array_values(array_intersect(array_keys(LMEG_APP_TOPICS), (array) $req->get_param('topics'))));
    if ($row) $wpdb->update($t, $data, ['id' => $row->id]);
    else $wpdb->insert($t, $data + ['device_id' => $device, 'topics' => $data['topics'] ?? wp_json_encode(array_keys(LMEG_APP_TOPICS)), 'created_at' => current_time('mysql')]);
    $topics = lmeg_app_topics_parse($wpdb->get_var($wpdb->prepare("SELECT topics FROM $t WHERE device_id = %s", $device)));
    return rest_ensure_response(['registered' => true, 'topics' => $topics]);
}

/* ---------------------------------------------------------------------------
 * Push sending (Expo push service)
 * ------------------------------------------------------------------------- */

add_action('lmeg_app_push_send', 'lmeg_app_push_send', 10, 3);

/**
 * Send one push to every device that wants its topic (and is in its city, if
 * set). Skips devices that already had 3 pushes in 7 days, except presales.
 * $fan_ids: send only to these fans' devices (e.g. presale reminders), still
 * filtered by topic. City may be a comma-separated list.
 * Returns ['sent' => n, 'skipped' => n, 'failed' => n].
 */
function lmeg_app_push_send($push_id, $only_device = '', $fan_ids = null) {
    global $wpdb;
    $p = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . lmeg_app_t('pushes') . " WHERE id = %d", (int) $push_id));
    if (!$p) return null;
    if (!$only_device && $p->status === 'sent') return null;
    $d = lmeg_app_t('devices');
    $log = lmeg_app_t('push_log');
    $subs = $wpdb->prefix . LMEG_TABLE;
    $sql = "SELECT d.device_id, d.expo_token FROM $d d LEFT JOIN $subs s ON s.id = d.fan_id WHERE d.expo_token <> '' AND d.push_enabled = 1";
    $args = [];
    if ($only_device) { $sql .= ' AND d.device_id = %s'; $args[] = $only_device; }
    else {
        $sql .= ' AND d.topics LIKE %s';
        $args[] = '%"' . $wpdb->esc_like($p->topic) . '"%';
        $cities = array_filter(array_map('trim', explode(',', (string) $p->city)));
        if ($cities) { $sql .= ' AND s.city IN (' . implode(',', array_fill(0, count($cities), '%s')) . ')'; $args = array_merge($args, $cities); }
        if (is_array($fan_ids)) {
            $ids = array_filter(array_map('intval', $fan_ids));
            if (!$ids) $ids = [0];
            $sql .= ' AND d.fan_id IN (' . implode(',', $ids) . ')';
        }
    }
    $rows = (array) $wpdb->get_results($args ? $wpdb->prepare($sql, $args) : $sql);
    $since = gmdate('Y-m-d H:i:s', current_time('timestamp') - 7 * DAY_IN_SECONDS);
    $sent = $skipped = $failed = 0;
    $batch = [];
    foreach ($rows as $r) {
        if (!$only_device && $p->topic !== 'presales') {
            $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $log WHERE device_id = %s AND sent_at >= %s", $r->device_id, $since));
            if ($n >= LMEG_APP_PUSH_WEEKLY_CAP) { $skipped++; continue; }
        }
        $batch[] = $r;
    }
    foreach (array_chunk($batch, 100) as $chunk) {
        $messages = array_map(function ($r) use ($p) {
            return ['to' => $r->expo_token, 'title' => $p->title, 'body' => $p->body, 'sound' => 'default', 'data' => ['url' => $p->url, 'push_id' => (int) $p->id]];
        }, $chunk);
        $res = wp_remote_post('https://exp.host/--/api/v2/push/send', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'    => wp_json_encode($messages),
        ]);
        $tickets = json_decode((string) wp_remote_retrieve_body($res), true)['data'] ?? [];
        foreach ($chunk as $i => $r) {
            $t = $tickets[$i] ?? null;
            if (($t['status'] ?? '') === 'ok') {
                $sent++;
                $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $log (push_id, device_id, sent_at) VALUES (%d, %s, %s)", (int) $p->id, $r->device_id, current_time('mysql')));
            } else {
                $failed++;
                if (($t['details']['error'] ?? '') === 'DeviceNotRegistered') $wpdb->update($d, ['expo_token' => ''], ['device_id' => $r->device_id]);
            }
        }
    }
    if (!$only_device) {
        $wpdb->update(lmeg_app_t('pushes'), ['status' => 'sent', 'sent_at' => current_time('mysql'), 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed], ['id' => $p->id]);
    }
    return ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
}

/* ---------------------------------------------------------------------------
 * Admin — Fanloop › Push
 * ------------------------------------------------------------------------- */

add_action('admin_menu', function () {
    add_submenu_page('lmeg', 'Push', 'Push', 'manage_options', 'lmeg-app-push', 'lmeg_app_push_admin_page');
}, 29);

function lmeg_app_push_admin_page() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $pt = lmeg_app_t('pushes');
    $dt = lmeg_app_t('devices');
    $notice = '';
    $err = '';

    if (!empty($_POST['lmeg_push_action']) && check_admin_referer('lmeg_push', 'lmeg_push_nonce')) {
        $act = sanitize_key($_POST['lmeg_push_action']);
        if ($act === 'compose') {
            $title = mb_substr(sanitize_text_field(wp_unslash($_POST['title'] ?? '')), 0, 80);
            $body  = mb_substr(sanitize_textarea_field(wp_unslash($_POST['body'] ?? '')), 0, 200);
            $topic = sanitize_key($_POST['topic'] ?? 'news');
            $link  = (string) wp_unslash($_POST['link'] ?? '/');
            if ($link === 'custom') $link = (string) wp_unslash($_POST['custom_path'] ?? '/');
            $link  = '/' . ltrim(preg_replace('#[^A-Za-z0-9/_\-?=&]#', '', $link), '/');
            $city  = mb_substr(sanitize_text_field(wp_unslash($_POST['city'] ?? '')), 0, 120);
            $when  = sanitize_text_field(wp_unslash($_POST['when'] ?? ''));
            if ($title === '' || $body === '') $err = 'Write a title and a message.';
            elseif (!isset(LMEG_APP_TOPICS[$topic])) $err = 'Pick a topic.';
            if (!$err) {
                $sched = $when !== '' ? get_gmt_from_date(str_replace('T', ' ', $when) . ':00') : '';
                $wpdb->insert($pt, [
                    'title' => $title, 'body' => $body, 'url' => $link, 'topic' => $topic, 'city' => $city,
                    'status' => $sched ? 'scheduled' : 'sending',
                    'scheduled_at' => $sched ? get_date_from_gmt($sched) : null,
                    'created_at' => current_time('mysql'),
                ]);
                $pid = (int) $wpdb->insert_id;
                if (!empty($_POST['test_device'])) {
                    $r = lmeg_app_push_send($pid, sanitize_text_field(wp_unslash($_POST['test_device'])));
                    $wpdb->update($pt, ['status' => 'test'], ['id' => $pid]);
                    $notice = $r && $r['sent'] ? 'Test push sent to that device.' : 'The test push didn’t go through (that device may not have a valid push token yet).';
                } elseif ($sched) {
                    wp_schedule_single_event(strtotime($sched), 'lmeg_app_push_send', [$pid]);
                    $notice = 'Scheduled for ' . get_date_from_gmt($sched, 'M j, g:i A') . '.';
                } else {
                    $r = lmeg_app_push_send($pid);
                    $notice = sprintf('Sent to %d device%s. %d skipped by the weekly limit, %d failed.', $r['sent'], $r['sent'] === 1 ? '' : 's', $r['skipped'], $r['failed']);
                }
            }
        } elseif ($act === 'cancel') {
            $pid = (int) ($_POST['push_id'] ?? 0);
            wp_clear_scheduled_hook('lmeg_app_push_send', [$pid]);
            $wpdb->update($pt, ['status' => 'cancelled'], ['id' => $pid, 'status' => 'scheduled']);
            $notice = 'Scheduled push cancelled.';
        } elseif ($act === 'settings') {
            update_option('lmeg_app_auth_settings', [
                'review_email'    => lmeg_app_norm_email(wp_unslash($_POST['review_email'] ?? '')),
                'review_code'     => preg_replace('/\D/', '', (string) ($_POST['review_code'] ?? '')),
                'apple_audiences' => sanitize_text_field(wp_unslash($_POST['apple_audiences'] ?? '')),
            ], false);
            $notice = 'Sign-in settings saved.';
        }
    }

    $devices = (int) $wpdb->get_var("SELECT COUNT(*) FROM $dt WHERE expo_token <> '' AND push_enabled = 1");
    $per_topic = [];
    foreach (LMEG_APP_TOPICS as $k => $v) $per_topic[$k] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $dt WHERE expo_token <> '' AND push_enabled = 1 AND topics LIKE %s", '%"' . $k . '"%'));
    $recent_devices = (array) $wpdb->get_results("SELECT d.device_id, d.platform, d.updated_at, s.email, s.phone FROM $dt d LEFT JOIN {$wpdb->prefix}" . LMEG_TABLE . " s ON s.id = d.fan_id WHERE d.expo_token <> '' ORDER BY d.updated_at DESC LIMIT 15");
    $pushes = (array) $wpdb->get_results("SELECT * FROM $pt ORDER BY id DESC LIMIT 30");
    $releases = function_exists('lmeg_releases_all') ? lmeg_releases_all(60) : [];
    $shows = (array) $wpdb->get_results("SELECT id, show_date, venue, city FROM {$wpdb->prefix}lmeg_tour_dates ORDER BY show_date DESC LIMIT 30");
    $s = lmeg_app_settings_get();
    ?>
    <div class="wrap">
        <h1>Push</h1>
        <p style="max-width:760px;">Send a notification to fans with the app. Fans choose their topics in the app; a push only reaches devices that want its topic. Each device gets at most <?php echo (int) LMEG_APP_PUSH_WEEKLY_CAP; ?> pushes a week, except presale reminders. Tapping the notification opens the screen you link.</p>
        <?php if ($notice) echo '<div class="notice notice-success"><p>' . esc_html($notice) . '</p></div>'; ?>
        <?php if ($err) echo '<div class="notice notice-error"><p>' . esc_html($err) . '</p></div>'; ?>
        <p><strong><?php echo (int) $devices; ?></strong> devices can receive pushes ·
            <?php echo esc_html(implode(' · ', array_map(function ($k) use ($per_topic) { return LMEG_APP_TOPICS[$k] . ' ' . $per_topic[$k]; }, array_keys(LMEG_APP_TOPICS)))); ?></p>

        <form method="post" style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 20px;max-width:760px;">
            <?php wp_nonce_field('lmeg_push', 'lmeg_push_nonce'); ?>
            <input type="hidden" name="lmeg_push_action" value="compose">
            <table class="form-table" role="presentation">
                <tr><th><label for="lmeg-push-title">Title</label></th><td><input id="lmeg-push-title" name="title" class="regular-text" maxlength="65" required placeholder="New single out now"></td></tr>
                <tr><th><label for="lmeg-push-body">Message</label></th><td><textarea id="lmeg-push-body" name="body" rows="3" class="large-text" maxlength="178" required placeholder="Rūaumoko ft. Rei is out. Hear it in the app."></textarea></td></tr>
                <tr><th><label for="lmeg-push-topic">Topic</label></th><td><select id="lmeg-push-topic" name="topic"><?php foreach (LMEG_APP_TOPICS as $k => $v) echo '<option value="' . esc_attr($k) . '">' . esc_html($v) . ' (' . (int) $per_topic[$k] . ')</option>'; ?></select></td></tr>
                <tr><th><label for="lmeg-push-link">Opens</label></th><td>
                    <select id="lmeg-push-link" name="link">
                        <option value="/">Home</option>
                        <option value="/music">Music</option>
                        <option value="/shows">Shows</option>
                        <optgroup label="A release"><?php foreach ($releases as $r) echo '<option value="/release/' . (int) $r->id . '">' . esc_html($r->title) . '</option>'; ?></optgroup>
                        <optgroup label="A show (and its Moments)"><?php foreach ($shows as $sh) echo '<option value="/show/' . (int) $sh->id . '">' . esc_html(date_i18n('M j', strtotime($sh->show_date)) . ' · ' . $sh->venue . ', ' . $sh->city) . '</option>'; ?></optgroup>
                        <option value="custom">Another screen…</option>
                    </select>
                    <input name="custom_path" placeholder="/release/12" style="margin-left:8px;width:160px;">
                </td></tr>
                <tr><th><label for="lmeg-push-city">City (optional)</label></th><td><input id="lmeg-push-city" name="city" class="regular-text" placeholder="Toronto"><p class="description">Only fans whose profile city matches. Leave empty for everyone with the topic.</p></td></tr>
                <tr><th><label for="lmeg-push-when">Send at (optional)</label></th><td><input id="lmeg-push-when" type="datetime-local" name="when"><p class="description">Leave empty to send now. Times are <?php echo esc_html(wp_timezone_string()); ?>.</p></td></tr>
                <tr><th><label for="lmeg-push-test">Test on one device</label></th><td>
                    <select id="lmeg-push-test" name="test_device"><option value="">No, send to fans</option><?php foreach ($recent_devices as $rd) echo '<option value="' . esc_attr($rd->device_id) . '">' . esc_html(($rd->email ?: $rd->phone ?: 'Signed out') . ' · ' . $rd->platform . ' · ' . substr($rd->device_id, 0, 8)) . '</option>'; ?></select>
                    <p class="description">Sends only to that device so you can check the wording and the link first.</p>
                </td></tr>
            </table>
            <?php submit_button('Send push', 'primary', 'submit', false); ?>
        </form>

        <h2 style="margin-top:28px;">Sent and scheduled</h2>
        <?php if (!$pushes) : ?><p>Nothing yet.</p><?php else : ?>
        <table class="widefat striped" style="max-width:1000px;">
            <thead><tr><th>When</th><th>Push</th><th>Topic</th><th>Opens</th><th>Status</th><th>Reached</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($pushes as $p) : ?>
                <tr>
                    <td><?php echo esc_html($p->sent_at ? date_i18n('M j, g:i A', strtotime($p->sent_at)) : ($p->scheduled_at ? date_i18n('M j, g:i A', strtotime($p->scheduled_at)) : '')); ?></td>
                    <td><strong><?php echo esc_html($p->title); ?></strong><br><span style="color:#50575e;"><?php echo esc_html($p->body); ?></span></td>
                    <td><?php echo esc_html(LMEG_APP_TOPICS[$p->topic] ?? $p->topic); ?><?php echo $p->city ? '<br>' . esc_html($p->city) : ''; ?></td>
                    <td><code><?php echo esc_html($p->url); ?></code></td>
                    <td><?php echo esc_html(ucfirst($p->status)); ?></td>
                    <td><?php echo (int) $p->sent; ?><?php echo $p->skipped ? ' · ' . (int) $p->skipped . ' capped' : ''; ?><?php echo $p->failed ? ' · ' . (int) $p->failed . ' failed' : ''; ?></td>
                    <td><?php if ($p->status === 'scheduled') : ?><form method="post"><?php wp_nonce_field('lmeg_push', 'lmeg_push_nonce'); ?><input type="hidden" name="lmeg_push_action" value="cancel"><input type="hidden" name="push_id" value="<?php echo (int) $p->id; ?>"><button class="button-link-delete">Cancel</button></form><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <h2 style="margin-top:28px;">Sign-in settings</h2>
        <form method="post" style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 20px;max-width:760px;">
            <?php wp_nonce_field('lmeg_push', 'lmeg_push_nonce'); ?>
            <input type="hidden" name="lmeg_push_action" value="settings">
            <p style="margin-top:0;">Fans sign in with a 6-digit code by email (through Brevo) or text (through Twilio), or with Apple on iPhone.</p>
            <table class="form-table" role="presentation">
                <tr><th><label for="lmeg-rev-email">App Review login</label></th><td>
                    <input id="lmeg-rev-email" name="review_email" class="regular-text" value="<?php echo esc_attr($s['review_email'] ?? ''); ?>" placeholder="review@yourdomain.com">
                    <input name="review_code" value="<?php echo esc_attr($s['review_code'] ?? ''); ?>" placeholder="6-digit code" maxlength="6" style="width:110px;">
                    <p class="description">Apple and Google reviewers sign in with this email and code (no email is sent). Give both in the store review notes. Leave empty to turn it off.</p>
                </td></tr>
                <tr><th><label for="lmeg-apple-aud">Sign in with Apple app IDs</label></th><td>
                    <input id="lmeg-apple-aud" name="apple_audiences" class="regular-text" value="<?php echo esc_attr($s['apple_audiences'] ?? 'com.portermedia.thn,host.exp.Exponent'); ?>">
                    <p class="description">The app's bundle ID, comma-separated. host.exp.Exponent allows testing in Expo Go; remove it at launch.</p>
                </td></tr>
            </table>
            <?php submit_button('Save sign-in settings', 'secondary', 'submit', false); ?>
        </form>
    </div>
    <?php
}
