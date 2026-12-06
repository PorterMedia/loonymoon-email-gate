<?php
/**
 * Plugin Name: Fanloop
 * Plugin URI:  https://loonymoonchild.com/
 * Description: Gate post content behind an email or phone opt-in. Captures address fields, broadcasts to subscribers via Brevo (email) and Twilio (SMS).
 * Version: 3.276.0
 * Author:      Porter Media
 * License:     GPL-2.0+
 * Text Domain: loonymoon-email-gate
 */

if (!defined('ABSPATH')) {
    exit;
}

define('LMEG_VERSION',     '3.276.0');
define('LMEG_DB_VERSION',  '3.105.0');
define('LMEG_TABLE',       'lmeg_subscribers');
define('LMEG_OPTION',      'lmeg_settings');
define('LMEG_COOKIE',      'lmeg_unlocked');
define('LMEG_PLUGIN_FILE', __FILE__);
define('LMEG_PLUGIN_DIR',  plugin_dir_path(__FILE__));
define('LMEG_PLUGIN_URL',  plugin_dir_url(__FILE__));

// GitHub repo for self-updater. Override in wp-config.php with:
//   define('LMEG_GITHUB_OWNER', 'yourname');
//   define('LMEG_GITHUB_REPO', 'loonymoon-email-gate');
if (!defined('LMEG_GITHUB_OWNER')) define('LMEG_GITHUB_OWNER', 'PorterMedia');
if (!defined('LMEG_GITHUB_REPO'))  define('LMEG_GITHUB_REPO',  'loonymoon-email-gate');

// How often WP re-checks GitHub for a new release, in minutes.
// Override in wp-config.php with: define('LMEG_UPDATE_INTERVAL_MINUTES', 15);
if (!defined('LMEG_UPDATE_INTERVAL_MINUTES')) define('LMEG_UPDATE_INTERVAL_MINUTES', 2);

/**
 * Optionally load shared credentials from a .env file so they don't have to
 * be re-entered in each artist site's admin. Looked up in order:
 *   1. path in the LMEG_ENV_FILE constant (wp-config.php)
 *   2. wp-content/.env
 *   3. one level above the WordPress root (a common, web-inaccessible spot)
 * Only LMEG_-prefixed KEY=VALUE lines are turned into constants — safe, and
 * it won't clobber anything already defined in wp-config.php.
 */
function lmeg_load_env_file() {
    $candidates = [];
    if (defined('LMEG_ENV_FILE')) $candidates[] = LMEG_ENV_FILE;
    if (defined('WP_CONTENT_DIR')) $candidates[] = WP_CONTENT_DIR . '/.env';
    if (defined('ABSPATH')) $candidates[] = dirname(ABSPATH) . '/.env';

    foreach ($candidates as $file) {
        if (!$file || !is_readable($file)) continue;
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            $pos = strpos($line, '=');
            if ($pos === false) continue;
            $k = trim(substr($line, 0, $pos));
            $v = trim(substr($line, $pos + 1));
            // strip surrounding quotes
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                $v = substr($v, 1, -1);
            }
            if (preg_match('/^LMEG_[A-Z0-9_]+$/', $k) && !defined($k)) {
                define($k, $v);
            }
        }
        break; // first readable file wins
    }
}
lmeg_load_env_file();

require_once LMEG_PLUGIN_DIR . 'includes/i18n.php';
require_once LMEG_PLUGIN_DIR . 'includes/icons.php';
require_once LMEG_PLUGIN_DIR . 'includes/security.php';
require_once LMEG_PLUGIN_DIR . 'includes/charts.php';
require_once LMEG_PLUGIN_DIR . 'includes/email.php';
require_once LMEG_PLUGIN_DIR . 'includes/tags.php';
require_once LMEG_PLUGIN_DIR . 'includes/sending.php';
require_once LMEG_PLUGIN_DIR . 'includes/sequences.php';
require_once LMEG_PLUGIN_DIR . 'includes/members.php';
require_once LMEG_PLUGIN_DIR . 'includes/shortcodes.php';
require_once LMEG_PLUGIN_DIR . 'includes/shop.php';
require_once LMEG_PLUGIN_DIR . 'includes/fans.php';
require_once LMEG_PLUGIN_DIR . 'includes/smartlinks.php';
require_once LMEG_PLUGIN_DIR . 'includes/link-tracking.php';
require_once LMEG_PLUGIN_DIR . 'includes/admin-nav.php';
require_once LMEG_PLUGIN_DIR . 'includes/admin-polish.php';
require_once LMEG_PLUGIN_DIR . 'includes/biopage.php';
require_once LMEG_PLUGIN_DIR . 'includes/drops.php';
require_once LMEG_PLUGIN_DIR . 'includes/collect.php';
require_once LMEG_PLUGIN_DIR . 'includes/square.php';
require_once LMEG_PLUGIN_DIR . 'includes/products.php';
require_once LMEG_PLUGIN_DIR . 'includes/previews.php';
require_once LMEG_PLUGIN_DIR . 'includes/cart.php';
require_once LMEG_PLUGIN_DIR . 'includes/discounts.php';
require_once LMEG_PLUGIN_DIR . 'includes/abandoned.php';
require_once LMEG_PLUGIN_DIR . 'includes/orders.php';
require_once LMEG_PLUGIN_DIR . 'includes/waitlist.php';
require_once LMEG_PLUGIN_DIR . 'includes/bundles.php';
require_once LMEG_PLUGIN_DIR . 'includes/shows.php';
require_once LMEG_PLUGIN_DIR . 'includes/purchases.php';
require_once LMEG_PLUGIN_DIR . 'includes/journey.php';
require_once LMEG_PLUGIN_DIR . 'includes/brain.php';
require_once LMEG_PLUGIN_DIR . 'includes/engage.php';
require_once LMEG_PLUGIN_DIR . 'includes/instagram.php';
require_once LMEG_PLUGIN_DIR . 'includes/tiktok.php';
require_once LMEG_PLUGIN_DIR . 'includes/spotify.php';
require_once LMEG_PLUGIN_DIR . 'includes/s4a.php';
require_once LMEG_PLUGIN_DIR . 'includes/spotify-insights.php';
require_once LMEG_PLUGIN_DIR . 'includes/daily-brief.php';
require_once LMEG_PLUGIN_DIR . 'includes/stage.php';
require_once LMEG_PLUGIN_DIR . 'includes/geo-home.php';
require_once LMEG_PLUGIN_DIR . 'includes/plan-brief.php';
require_once LMEG_PLUGIN_DIR . 'includes/plan-costs.php';
require_once LMEG_PLUGIN_DIR . 'includes/plan.php';
require_once LMEG_PLUGIN_DIR . 'includes/plan-print.php';
require_once LMEG_PLUGIN_DIR . 'includes/qr.php';
require_once LMEG_PLUGIN_DIR . 'includes/admin-ui.php';
require_once LMEG_PLUGIN_DIR . 'includes/releases.php';
require_once LMEG_PLUGIN_DIR . 'includes/wallet.php';
require_once LMEG_PLUGIN_DIR . 'includes/app-api.php';
require_once LMEG_PLUGIN_DIR . 'includes/app-early.php';
require_once LMEG_PLUGIN_DIR . 'includes/app-settings.php';
require_once LMEG_PLUGIN_DIR . 'includes/app-moments.php';
require_once LMEG_PLUGIN_DIR . 'includes/app-accounts.php';
require_once LMEG_PLUGIN_DIR . 'includes/app-presales.php';
require_once LMEG_PLUGIN_DIR . 'includes/presaves.php';
require_once LMEG_PLUGIN_DIR . 'includes/ai.php';
require_once LMEG_PLUGIN_DIR . 'includes/social.php';
require_once LMEG_PLUGIN_DIR . 'includes/updater.php';
require_once LMEG_PLUGIN_DIR . 'includes/admin.php';

/* ---------------------------------------------------------------------------
 * Activation / migration
 * ------------------------------------------------------------------------- */

register_activation_hook(__FILE__, 'lmeg_activate');
function lmeg_activate() {
    lmeg_create_tables();
    if (!get_option(LMEG_OPTION)) {
        add_option(LMEG_OPTION, lmeg_default_settings());
    }
    update_option('lmeg_db_version', LMEG_DB_VERSION);
    if (!wp_next_scheduled('lmeg_broadcast_tick')) {
        wp_schedule_event(time() + 60, 'lmeg_minute', 'lmeg_broadcast_tick');
    }
}

register_deactivation_hook(__FILE__, 'lmeg_deactivate');
function lmeg_deactivate() {
    $ts = wp_next_scheduled('lmeg_broadcast_tick');
    if ($ts) wp_unschedule_event($ts, 'lmeg_broadcast_tick');
    $ts = wp_next_scheduled('lmeg_updater_tick');
    if ($ts) wp_unschedule_event($ts, 'lmeg_updater_tick');
}

add_action('plugins_loaded', 'lmeg_maybe_migrate');
function lmeg_maybe_migrate() {
    $current = get_option('lmeg_db_version', '0');
    if (!version_compare($current, LMEG_DB_VERSION, '<')) {
        return;
    }

    global $wpdb;

    // v1 → v2: subscribers table relaxed (nullable email, dropped old UNIQUE).
    if (version_compare($current, '2.0.0', '<')) {
        $wpdb->suppress_errors(true);
        $wpdb->query("ALTER TABLE {$wpdb->prefix}" . LMEG_TABLE . " DROP INDEX email");
        $wpdb->query("ALTER TABLE {$wpdb->prefix}" . LMEG_TABLE . " MODIFY email VARCHAR(190) DEFAULT NULL");
        $wpdb->suppress_errors(false);
    }

    // Always (re)run dbDelta to pick up any new columns.
    lmeg_create_tables();

    // v1 → v2: backfill contact_type.
    if (version_compare($current, '2.0.0', '<')) {
        $wpdb->query("UPDATE {$wpdb->prefix}" . LMEG_TABLE . " SET contact_type = 'email' WHERE contact_type IS NULL OR contact_type = ''");
    }

    // v2.0 → v2.1: stamp existing log rows with their broadcast's channel
    // (was always 'email' or 'sms' before — auto routing didn't exist yet).
    if (version_compare($current, '2.1.0', '<')) {
        $bcast_tbl = $wpdb->prefix . 'lmeg_broadcasts';
        $log_tbl   = $wpdb->prefix . 'lmeg_broadcast_log';
        $wpdb->query("UPDATE $log_tbl l JOIN $bcast_tbl b ON b.id = l.broadcast_id SET l.channel = b.channel WHERE l.channel = 'email' AND b.channel IN ('email','sms')");
    }

    // v2.28: Mailgun removed entirely — Brevo is the only email provider.
    // Scrub the dead settings keys so nothing can route to Mailgun again.
    if (version_compare($current, '2.46.0', '<')) {
        $opts = get_option(LMEG_OPTION, []);
        if (is_array($opts)) {
            unset($opts['email_provider'], $opts['mailgun_api_key'], $opts['mailgun_domain'],
                  $opts['mailgun_region'], $opts['mailgun_from_email'], $opts['mailgun_from_name']);
            update_option(LMEG_OPTION, $opts);
        }
    }

    // v2.3 → v2.4: backfill auto-tags for everyone already in the table.
    // Cheap on small lists; on huge lists the activation may pause briefly.
    if (version_compare($current, '2.4.0', '<')) {
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}" . LMEG_TABLE);
        if ($rows) {
            foreach ($rows as $r) {
                lmeg_apply_auto_tags($r);
            }
        }
    }

    // White-label (2.57): seed THIS existing install's brand so nothing the
    // fans see changes. Only fires on upgrade — a fresh install sets its
    // db_version to current at activation, so this block is skipped and its
    // brand falls back to the site name until the artist sets it.
    if (version_compare($current, '2.57.0', '<')) {
        $opt = get_option(LMEG_OPTION);
        if (is_array($opt)) {
            if (empty($opt['community_name'])) $opt['community_name'] = 'the Loonybin';
            if (empty($opt['artist_name']))    $opt['artist_name']    = 'LOONY';
            update_option(LMEG_OPTION, $opt);
        }
    }

    // Deliverability (2.56): every pre-existing subscriber counts as
    // confirmed — double opt-in only ever gates signups made AFTER it's on.
    if (version_compare($current, '2.56.0', '<')) {
        $wpdb->query("UPDATE {$wpdb->prefix}" . LMEG_TABLE . " SET confirmed_at = created_at WHERE confirmed_at IS NULL");
    }

    update_option('lmeg_db_version', LMEG_DB_VERSION);
}

function lmeg_create_tables() {
    global $wpdb;
    $charset    = $wpdb->get_charset_collate();
    $subs       = $wpdb->prefix . LMEG_TABLE;
    $broadcasts = $wpdb->prefix . 'lmeg_broadcasts';
    $log        = $wpdb->prefix . 'lmeg_broadcast_log';

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    dbDelta("CREATE TABLE $subs (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        contact_type VARCHAR(10) NOT NULL DEFAULT 'email',
        email VARCHAR(190) DEFAULT NULL,
        phone VARCHAR(32) DEFAULT NULL,
        country VARCHAR(2) DEFAULT NULL,
        street VARCHAR(190) DEFAULT NULL,
        city VARCHAR(120) DEFAULT NULL,
        region VARCHAR(120) DEFAULT NULL,
        postal_code VARCHAR(20) DEFAULT NULL,
        post_id BIGINT(20) UNSIGNED DEFAULT NULL,
        ip VARCHAR(45) DEFAULT NULL,
        user_agent VARCHAR(255) DEFAULT NULL,
        referrer VARCHAR(255) DEFAULT NULL,
        unsubscribed_at DATETIME DEFAULT NULL,
        welcome_sent_at DATETIME DEFAULT NULL,
        email_status VARCHAR(12) NOT NULL DEFAULT 'ok',
        email_status_at DATETIME DEFAULT NULL,
        confirmed_at DATETIME DEFAULT NULL,
        lang VARCHAR(5) DEFAULT NULL,
        member_tier_id BIGINT(20) UNSIGNED DEFAULT NULL,
        member_status VARCHAR(20) NOT NULL DEFAULT 'free',
        stripe_customer_id VARCHAR(64) DEFAULT NULL,
        stripe_subscription_id VARCHAR(64) DEFAULT NULL,
        member_expires_at DATETIME DEFAULT NULL,
        billing_interval VARCHAR(10) DEFAULT NULL,
        referral_code VARCHAR(12) DEFAULT NULL,
        referred_by BIGINT(20) UNSIGNED DEFAULT NULL,
        first_name VARCHAR(80) DEFAULT NULL,
        notes TEXT DEFAULT NULL,
        member_revenue_cents BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_email (email),
        UNIQUE KEY uniq_phone (phone),
        UNIQUE KEY uniq_refcode (referral_code),
        KEY idx_unsub (unsubscribed_at),
        KEY idx_member (member_tier_id, member_status),
        KEY idx_stripe_sub (stripe_subscription_id),
        KEY idx_stripe_cust (stripe_customer_id),
        KEY idx_referred_by (referred_by),
        KEY idx_created (created_at),
        KEY idx_country (country)
    ) $charset;");

    dbDelta("CREATE TABLE $broadcasts (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        channel VARCHAR(10) NOT NULL DEFAULT 'auto',
        subject VARCHAR(255) DEFAULT NULL,
        body LONGTEXT DEFAULT NULL,
        body_sms LONGTEXT DEFAULT NULL,
        country_filter VARCHAR(2) DEFAULT NULL,
        tag_filter TEXT DEFAULT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'queued',
        total INT UNSIGNED NOT NULL DEFAULT 0,
        sent INT UNSIGNED NOT NULL DEFAULT 0,
        failed INT UNSIGNED NOT NULL DEFAULT 0,
        scheduled_for DATETIME DEFAULT NULL,
        created_by BIGINT(20) UNSIGNED DEFAULT NULL,
        created_at DATETIME NOT NULL,
        completed_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY idx_scheduled (scheduled_for, status)
    ) $charset;");

    dbDelta("CREATE TABLE $log (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        broadcast_id BIGINT(20) UNSIGNED NOT NULL,
        subscriber_id BIGINT(20) UNSIGNED NOT NULL,
        channel VARCHAR(10) NOT NULL DEFAULT 'email',
        recipient VARCHAR(190) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        error TEXT DEFAULT NULL,
        sent_at DATETIME DEFAULT NULL,
        send_after DATETIME DEFAULT NULL,
        opened_at DATETIME DEFAULT NULL,
        first_clicked_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY idx_broadcast (broadcast_id),
        KEY idx_status (status)
    ) $charset;");

    $events   = $wpdb->prefix . 'lmeg_broadcast_events';
    dbDelta("CREATE TABLE $events (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        broadcast_id BIGINT(20) UNSIGNED NOT NULL,
        subscriber_id BIGINT(20) UNSIGNED NOT NULL,
        event_type VARCHAR(10) NOT NULL,
        source VARCHAR(16) NOT NULL DEFAULT 'broadcast',
        source_ref BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        url VARCHAR(500) DEFAULT NULL,
        ip VARCHAR(45) DEFAULT NULL,
        user_agent VARCHAR(255) DEFAULT NULL,
        dwell_ms INT UNSIGNED DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_bcast_type (broadcast_id, event_type),
        KEY idx_source (source, source_ref, event_type),
        KEY idx_sub (subscriber_id),
        KEY idx_type_created (event_type, created_at)
    ) $charset;");

    $tags     = $wpdb->prefix . 'lmeg_tags';
    $subtags  = $wpdb->prefix . 'lmeg_subscriber_tags';

    dbDelta("CREATE TABLE $tags (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        slug VARCHAR(64) NOT NULL,
        name VARCHAR(120) NOT NULL,
        color VARCHAR(7) NOT NULL DEFAULT '#6b7280',
        is_auto TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_slug (slug)
    ) $charset;");

    dbDelta("CREATE TABLE $subtags (
        subscriber_id BIGINT(20) UNSIGNED NOT NULL,
        tag_id BIGINT(20) UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (subscriber_id, tag_id),
        KEY idx_tag (tag_id)
    ) $charset;");

    $segments  = $wpdb->prefix . 'lmeg_segments';
    $templates = $wpdb->prefix . 'lmeg_templates';
    $seqs      = $wpdb->prefix . 'lmeg_sequences';
    $seqsteps  = $wpdb->prefix . 'lmeg_sequence_steps';
    $seqenr    = $wpdb->prefix . 'lmeg_sequence_enrollments';

    dbDelta("CREATE TABLE $segments (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(160) NOT NULL,
        tag_ids TEXT NOT NULL,
        match_mode VARCHAR(4) NOT NULL DEFAULT 'any',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id)
    ) $charset;");

    dbDelta("CREATE TABLE $templates (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(160) NOT NULL,
        subject VARCHAR(255) DEFAULT NULL,
        body_email LONGTEXT DEFAULT NULL,
        body_sms LONGTEXT DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id)
    ) $charset;");

    dbDelta("CREATE TABLE $seqs (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(160) NOT NULL,
        trigger_tag_id BIGINT(20) UNSIGNED DEFAULT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_trigger (trigger_tag_id)
    ) $charset;");

    dbDelta("CREATE TABLE $seqsteps (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        sequence_id BIGINT(20) UNSIGNED NOT NULL,
        position INT UNSIGNED NOT NULL DEFAULT 1,
        delay_days INT UNSIGNED NOT NULL DEFAULT 0,
        subject VARCHAR(255) DEFAULT NULL,
        body_email LONGTEXT DEFAULT NULL,
        body_email_blocks LONGTEXT DEFAULT NULL,
        body_sms LONGTEXT DEFAULT NULL,
        sends BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY idx_seq_pos (sequence_id, position)
    ) $charset;");

    dbDelta("CREATE TABLE $seqenr (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        subscriber_id BIGINT(20) UNSIGNED NOT NULL,
        sequence_id BIGINT(20) UNSIGNED NOT NULL,
        current_position INT UNSIGNED NOT NULL DEFAULT 1,
        next_send_at DATETIME DEFAULT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        enrolled_at DATETIME NOT NULL,
        completed_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_sub_seq (subscriber_id, sequence_id),
        KEY idx_next (status, next_send_at)
    ) $charset;");

    $tiers    = $wpdb->prefix . 'lmeg_tiers';
    $magic    = $wpdb->prefix . 'lmeg_magic_links';
    $stevents = $wpdb->prefix . 'lmeg_stripe_events';

    dbDelta("CREATE TABLE $tiers (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        slug VARCHAR(64) NOT NULL,
        name VARCHAR(120) NOT NULL,
        description TEXT DEFAULT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        currency VARCHAR(3) NOT NULL DEFAULT 'USD',
        price_monthly INT UNSIGNED DEFAULT NULL,
        price_annual INT UNSIGNED DEFAULT NULL,
        stripe_price_monthly VARCHAR(64) DEFAULT NULL,
        stripe_price_annual VARCHAR(64) DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_slug (slug)
    ) $charset;");

    dbDelta("CREATE TABLE $magic (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        subscriber_id BIGINT(20) UNSIGNED NOT NULL,
        token_hash VARCHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_token (token_hash),
        KEY idx_sub (subscriber_id)
    ) $charset;");

    dbDelta("CREATE TABLE $stevents (
        event_id VARCHAR(64) NOT NULL,
        event_type VARCHAR(64) NOT NULL,
        subscriber_id BIGINT(20) UNSIGNED DEFAULT NULL,
        processed_at DATETIME NOT NULL,
        PRIMARY KEY  (event_id)
    ) $charset;");

    $sgrants = $wpdb->prefix . 'lmeg_soft_grants';
    dbDelta("CREATE TABLE $sgrants (
        subscriber_id BIGINT(20) UNSIGNED NOT NULL,
        post_id BIGINT(20) UNSIGNED NOT NULL,
        granted_at DATETIME NOT NULL,
        PRIMARY KEY  (subscriber_id, post_id),
        KEY idx_post (post_id)
    ) $charset;");

    $smart = $wpdb->prefix . 'lmeg_smartlinks';
    dbDelta("CREATE TABLE $smart (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        slug VARCHAR(64) NOT NULL,
        target_url TEXT NOT NULL,
        clicks BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        last_clicked_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_slug (slug)
    ) $charset;");

    $drops = $wpdb->prefix . 'lmeg_drops';
    dbDelta("CREATE TABLE $drops (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(200) NOT NULL,
        slug VARCHAR(80) NOT NULL,
        cover_url TEXT,
        description TEXT,
        release_at DATETIME DEFAULT NULL,
        links LONGTEXT,
        notify_tag_id BIGINT(20) UNSIGNED DEFAULT NULL,
        audience VARCHAR(10) NOT NULL DEFAULT 'notify',
        email_subject VARCHAR(200) DEFAULT NULL,
        email_body LONGTEXT,
        sms_body TEXT,
        status VARCHAR(12) NOT NULL DEFAULT 'draft',
        broadcast_id BIGINT(20) UNSIGNED DEFAULT NULL,
        broadcast_sent TINYINT(1) NOT NULL DEFAULT 0,
        notify_count BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_slug (slug),
        KEY idx_status (status),
        KEY idx_release (release_at)
    ) $charset;");

    $sps = $wpdb->prefix . 'lmeg_spotify_snapshots';
    dbDelta("CREATE TABLE $sps (
        snap_date DATE NOT NULL,
        followers BIGINT(20) UNSIGNED DEFAULT NULL,
        popularity INT DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (snap_date)
    ) $charset;");

    $social = $wpdb->prefix . 'lmeg_social_snapshots';
    dbDelta("CREATE TABLE $social (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        platform VARCHAR(16) NOT NULL,
        snap_date DATE NOT NULL,
        followers BIGINT(20) UNSIGNED DEFAULT NULL,
        media_count BIGINT(20) UNSIGNED DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_platform_date (platform, snap_date)
    ) $charset;");

    $igr = $wpdb->prefix . 'lmeg_ig_rules';
    $igm = $wpdb->prefix . 'lmeg_ig_messages';
    dbDelta("CREATE TABLE $igr (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        keyword VARCHAR(80) NOT NULL,
        reply_text TEXT NOT NULL,
        collect_email TINYINT(1) NOT NULL DEFAULT 0,
        add_tag VARCHAR(60) DEFAULT NULL,
        on_comment TINYINT(1) NOT NULL DEFAULT 0,
        public_reply VARCHAR(300) DEFAULT NULL,
        buttons VARCHAR(300) DEFAULT NULL,
        hits BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id)
    ) $charset;");
    dbDelta("CREATE TABLE $igm (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        ig_user_id VARCHAR(64) NOT NULL,
        username VARCHAR(120) DEFAULT NULL,
        direction VARCHAR(4) NOT NULL DEFAULT 'in',
        source VARCHAR(12) NOT NULL DEFAULT 'dm',
        text TEXT,
        rule_id BIGINT(20) UNSIGNED DEFAULT NULL,
        subscriber_id BIGINT(20) UNSIGNED DEFAULT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_user (ig_user_id),
        KEY idx_created (created_at),
        KEY idx_sub (subscriber_id)
    ) $charset;");

    $tour = $wpdb->prefix . 'lmeg_tour_dates';
    dbDelta("CREATE TABLE $tour (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        show_date DATE NOT NULL,
        venue VARCHAR(190) NOT NULL,
        city VARCHAR(120) NOT NULL,
        region VARCHAR(120) DEFAULT NULL,
        ticket_url TEXT,
        presale_url TEXT,
        presale_members_only TINYINT(1) NOT NULL DEFAULT 1,
        status VARCHAR(16) NOT NULL DEFAULT 'onsale',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_date (show_date)
    ) $charset;");

    $surveys = $wpdb->prefix . 'lmeg_surveys';
    $votes   = $wpdb->prefix . 'lmeg_survey_votes';
    dbDelta("CREATE TABLE $surveys (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        question VARCHAR(255) NOT NULL,
        options_json TEXT NOT NULL,
        is_open TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id)
    ) $charset;");
    dbDelta("CREATE TABLE $votes (
        survey_id BIGINT(20) UNSIGNED NOT NULL,
        subscriber_id BIGINT(20) UNSIGNED NOT NULL,
        option_idx INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (survey_id, subscriber_id),
        KEY idx_survey (survey_id)
    ) $charset;");

    $contests = $wpdb->prefix . 'lmeg_contests';
    $entries  = $wpdb->prefix . 'lmeg_contest_entries';
    dbDelta("CREATE TABLE $contests (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(190) NOT NULL,
        description TEXT,
        ends_at DATETIME DEFAULT NULL,
        winner_subscriber_id BIGINT(20) UNSIGNED DEFAULT NULL,
        is_open TINYINT(1) NOT NULL DEFAULT 1,
        referral_bonus TINYINT(1) NOT NULL DEFAULT 1,
        page_url TEXT,
        success_message TEXT,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id)
    ) $charset;");
    dbDelta("CREATE TABLE $entries (
        contest_id BIGINT(20) UNSIGNED NOT NULL,
        subscriber_id BIGINT(20) UNSIGNED NOT NULL,
        entries INT UNSIGNED NOT NULL DEFAULT 1,
        entered_at DATETIME NOT NULL,
        PRIMARY KEY  (contest_id, subscriber_id),
        KEY idx_contest (contest_id)
    ) $charset;");

    $orders = $wpdb->prefix . 'lmeg_shop_orders';
    dbDelta("CREATE TABLE $orders (
        shopify_order_id BIGINT(20) UNSIGNED NOT NULL,
        order_number VARCHAR(32) DEFAULT NULL,
        email VARCHAR(190) DEFAULT NULL,
        phone VARCHAR(32) DEFAULT NULL,
        subscriber_id BIGINT(20) UNSIGNED DEFAULT NULL,
        broadcast_id BIGINT(20) UNSIGNED DEFAULT NULL,
        attribution VARCHAR(16) NOT NULL DEFAULT 'none',
        total_cents INT UNSIGNED NOT NULL DEFAULT 0,
        currency VARCHAR(3) NOT NULL DEFAULT 'USD',
        ordered_at DATETIME DEFAULT NULL,
        synced_at DATETIME NOT NULL,
        PRIMARY KEY  (shopify_order_id),
        KEY idx_broadcast (broadcast_id),
        KEY idx_subscriber (subscriber_id),
        KEY idx_ordered (ordered_at)
    ) $charset;");

    $aband = $wpdb->prefix . 'lmeg_shop_abandoned';
    dbDelta("CREATE TABLE $aband (
        checkout_id BIGINT(20) UNSIGNED NOT NULL,
        token VARCHAR(64) DEFAULT NULL,
        email VARCHAR(190) DEFAULT NULL,
        subscriber_id BIGINT(20) UNSIGNED DEFAULT NULL,
        recovery_url TEXT,
        total_cents INT UNSIGNED NOT NULL DEFAULT 0,
        currency VARCHAR(3) NOT NULL DEFAULT 'USD',
        checkout_at DATETIME DEFAULT NULL,
        recovered TINYINT(1) NOT NULL DEFAULT 0,
        tagged TINYINT(1) NOT NULL DEFAULT 0,
        synced_at DATETIME NOT NULL,
        PRIMARY KEY  (checkout_id),
        KEY idx_subscriber (subscriber_id),
        KEY idx_email (email),
        KEY idx_recovered (recovered)
    ) $charset;");

    // Native digital products / "drops" (BETA) — one-off Stripe sales.
    $products = $wpdb->prefix . 'lmeg_products';
    dbDelta("CREATE TABLE $products (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(190) NOT NULL,
        slug VARCHAR(190) NOT NULL,
        description TEXT,
        cover_url VARCHAR(500) DEFAULT NULL,
        preview_url VARCHAR(500) DEFAULT NULL,
        gallery TEXT,
        video_url VARCHAR(500) DEFAULT NULL,
        personalization VARCHAR(255) DEFAULT NULL,
        badge VARCHAR(60) DEFAULT NULL,
        size_chart TEXT,
        faq TEXT,
        preorder_at DATETIME DEFAULT NULL,
        sale_ends_at DATETIME DEFAULT NULL,
        featured TINYINT(1) NOT NULL DEFAULT 0,
        tags VARCHAR(255) DEFAULT NULL,
        weight_g INT UNSIGNED NOT NULL DEFAULT 0,
        price_cents INT UNSIGNED NOT NULL DEFAULT 0,
        compare_at_cents INT UNSIGNED NOT NULL DEFAULT 0,
        min_price_cents INT UNSIGNED NOT NULL DEFAULT 0,
        currency VARCHAR(3) NOT NULL DEFAULT 'USD',
        type VARCHAR(10) NOT NULL DEFAULT 'digital',
        processor VARCHAR(10) NOT NULL DEFAULT 'stripe',
        shipping_cents INT UNSIGNED NOT NULL DEFAULT 0,
        variants VARCHAR(255) DEFAULT NULL,
        variant_stock TEXT,
        qty_breaks TEXT,
        deliver_url VARCHAR(500) DEFAULT NULL,
        deliver_note TEXT,
        file_path VARCHAR(500) DEFAULT NULL,
        file_name VARCHAR(190) DEFAULT NULL,
        file_size BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        stock INT NOT NULL DEFAULT -1,
        sold INT UNSIGNED NOT NULL DEFAULT 0,
        status VARCHAR(12) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_slug (slug),
        KEY idx_status (status)
    ) $charset;");

    $purchases = $wpdb->prefix . 'lmeg_product_purchases';
    dbDelta("CREATE TABLE $purchases (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        product_id BIGINT(20) UNSIGNED NOT NULL,
        subscriber_id BIGINT(20) UNSIGNED DEFAULT NULL,
        email VARCHAR(190) DEFAULT NULL,
        amount_cents INT UNSIGNED NOT NULL DEFAULT 0,
        qty INT UNSIGNED NOT NULL DEFAULT 1,
        currency VARCHAR(3) NOT NULL DEFAULT 'USD',
        discount_code VARCHAR(60) DEFAULT NULL,
        discount_cents INT UNSIGNED NOT NULL DEFAULT 0,
        tax_cents INT UNSIGNED NOT NULL DEFAULT 0,
        note VARCHAR(500) DEFAULT NULL,
        personalization VARCHAR(255) DEFAULT NULL,
        admin_note VARCHAR(500) DEFAULT NULL,
        processor VARCHAR(10) NOT NULL DEFAULT 'stripe',
        stripe_session_id VARCHAR(120) DEFAULT NULL,
        provider_ref VARCHAR(120) DEFAULT NULL,
        variant VARCHAR(120) DEFAULT NULL,
        ship_name VARCHAR(190) DEFAULT NULL,
        ship_address TEXT,
        pickup_show VARCHAR(255) DEFAULT NULL,
        tracking VARCHAR(190) DEFAULT NULL,
        carrier VARCHAR(40) DEFAULT NULL,
        fulfillment VARCHAR(12) NOT NULL DEFAULT 'none',
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        access_token VARCHAR(64) DEFAULT NULL,
        access_count INT UNSIGNED NOT NULL DEFAULT 0,
        access_limit INT UNSIGNED NOT NULL DEFAULT 15,
        created_at DATETIME NOT NULL,
        paid_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_session (stripe_session_id),
        KEY idx_provider (provider_ref),
        KEY idx_product (product_id),
        KEY idx_sub (subscriber_id),
        KEY idx_fulfil (fulfillment),
        KEY idx_token (access_token),
        KEY idx_status_paid (status, paid_at)
    ) $charset;");

    $waitlist = $wpdb->prefix . 'lmeg_waitlist';
    dbDelta("CREATE TABLE $waitlist (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        product_id BIGINT(20) UNSIGNED NOT NULL,
        variant VARCHAR(120) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL,
        notified TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        notified_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY idx_product (product_id),
        KEY idx_notified (notified)
    ) $charset;");

    $abandoned = $wpdb->prefix . 'lmeg_abandoned';
    dbDelta("CREATE TABLE $abandoned (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        email VARCHAR(190) NOT NULL,
        token VARCHAR(64) NOT NULL,
        cart TEXT,
        total_cents INT UNSIGNED NOT NULL DEFAULT 0,
        currency VARCHAR(3) NOT NULL DEFAULT 'USD',
        recovered TINYINT(1) NOT NULL DEFAULT 0,
        nudged TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        recovered_at DATETIME DEFAULT NULL,
        nudged_at DATETIME DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_token (token),
        KEY idx_email (email),
        KEY idx_recovered (recovered)
    ) $charset;");

    $discounts = $wpdb->prefix . 'lmeg_discounts';
    dbDelta("CREATE TABLE $discounts (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        code VARCHAR(60) NOT NULL,
        kind VARCHAR(10) NOT NULL DEFAULT 'percent',
        value INT UNSIGNED NOT NULL DEFAULT 0,
        currency VARCHAR(3) NOT NULL DEFAULT 'USD',
        min_subtotal_cents INT UNSIGNED NOT NULL DEFAULT 0,
        max_uses INT UNSIGNED NOT NULL DEFAULT 0,
        used INT UNSIGNED NOT NULL DEFAULT 0,
        expires_at DATETIME DEFAULT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY uniq_code (code),
        KEY idx_status (status)
    ) $charset;");

    $bundles = $wpdb->prefix . 'lmeg_bundles';
    dbDelta("CREATE TABLE $bundles (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(190) NOT NULL,
        product_ids VARCHAR(255) NOT NULL DEFAULT '',
        pct TINYINT UNSIGNED NOT NULL DEFAULT 10,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_active (active)
    ) $charset;");

    // Tour dates — powers "pick up at the show" (manual, or auto-imported from
    // Bandsintown or the GigPress plugin). ext_id keys any external source (e.g.
    // a GigPress gp_id) so a re-sync updates its row instead of duplicating it.
    $shows = $wpdb->prefix . 'lmeg_shows';
    dbDelta("CREATE TABLE $shows (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        venue VARCHAR(190) NOT NULL DEFAULT '',
        city VARCHAR(120) NOT NULL DEFAULT '',
        region VARCHAR(120) NOT NULL DEFAULT '',
        country VARCHAR(2) NOT NULL DEFAULT '',
        show_date DATETIME DEFAULT NULL,
        pickup_note VARCHAR(255) NOT NULL DEFAULT '',
        source VARCHAR(16) NOT NULL DEFAULT 'manual',
        bit_id VARCHAR(64) DEFAULT NULL,
        ext_id VARCHAR(64) DEFAULT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_active (active),
        KEY idx_date (show_date),
        KEY idx_bit (bit_id),
        KEY idx_ext (ext_id)
    ) $charset;");

    // Fan journey events — pageviews + classified outbound clicks, tied to the
    // known fan (subscriber_id) when we can, else the anon visitor cookie.
    $journey = $wpdb->prefix . 'lmeg_journey_events';
    dbDelta("CREATE TABLE $journey (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        subscriber_id BIGINT(20) UNSIGNED DEFAULT NULL,
        anon_id VARCHAR(32) NOT NULL DEFAULT '',
        event_type VARCHAR(16) NOT NULL DEFAULT 'pageview',
        category VARCHAR(32) DEFAULT NULL,
        url VARCHAR(500) DEFAULT NULL,
        link_text VARCHAR(190) DEFAULT NULL,
        page_url VARCHAR(500) DEFAULT NULL,
        referrer VARCHAR(500) DEFAULT NULL,
        utm_source VARCHAR(120) NOT NULL DEFAULT '',
        utm_medium VARCHAR(120) NOT NULL DEFAULT '',
        utm_campaign VARCHAR(190) NOT NULL DEFAULT '',
        country VARCHAR(2) NOT NULL DEFAULT '',
        ip VARCHAR(45) NOT NULL DEFAULT '',
        user_agent VARCHAR(255) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_sub (subscriber_id),
        KEY idx_anon (anon_id),
        KEY idx_type_created (event_type, created_at),
        KEY idx_cat (category)
    ) $charset;");
}

/* ---------------------------------------------------------------------------
 * Settings
 * ------------------------------------------------------------------------- */

function lmeg_default_settings() {
    return [
        // Form copy
        'cookie_days'         => 30,
        'form_heading'        => 'Read the rest',
        'form_message'        => 'Enter your email or phone to unlock this post and future ones.',
        'button_text'         => 'Unlock',
        'consent_text'        => 'I agree to receive occasional emails or texts. Unsubscribe anytime.',
        'success_message'     => 'Thanks! Loading the post…',
        // Scope
        'gate_single_posts'   => 1,
        'gate_blog_index'     => 0,
        // Address fields
        'enable_address'      => 0,
        'address_required'    => 0,
        'address_message'     => 'Optional: where should we send mail?',
        // Retargeting pixels (fired on the front end of the artist's site)
        'pixels_enabled'      => 0,
        'pixel_meta'          => '',   // Meta/Facebook Pixel ID (numeric)
        'pixel_ga'            => '',   // Google gtag ID (G-… / AW-… / UA-…)
        'pixel_tiktok'        => '',   // TikTok Pixel ID
        // Brevo — the email provider
        'brevo_api_key'       => '',
        'double_optin'        => 0,
        // White-label branding (per artist)
        'community_name'      => '',   // fan-facing list/community name — "the LOONYBIN"
        'artist_name'         => '',   // the act — "LOONY" (sign-offs, AI persona)
        'digest_enabled'      => 1,
        'digest_email'        => '',
        'brief_enabled'       => 1,    // daily Spotify brief (sites with Spotify for Artists attached)
        'brief_email'         => '',   // blank = digest address, then admin email
        'brevo_from_email'    => '',
        'brevo_from_name'     => '',
        // Twilio
        'twilio_account_sid'  => '',
        'twilio_auth_token'   => '',
        'twilio_from_number'  => '',
        // Unsubscribe + feed teaser copy
        'unsub_footer_text'   => "Don't want these? Unsubscribe here: {unsub_url}",
        'feed_teaser_text'    => 'This post is for subscribers. Visit the site to read.',
        // Welcome email
        'welcome_enabled'     => 0,
        'welcome_subject'     => 'Welcome to {site_name}',
        'welcome_body'        => "Hi {name},\n\nThanks for subscribing to {site_name}. You'll hear from us soon.\n\n— The team",
        // Tracking
        'tracking_opens'      => 1,
        'tracking_clicks'     => 1,
        // Stripe / paid membership
        'stripe_mode'              => 'test',
        'stripe_test_pk'           => '',
        'stripe_test_sk'           => '',
        'stripe_test_webhook_sec'  => '',
        'stripe_live_pk'           => '',
        'stripe_live_sk'           => '',
        'stripe_live_webhook_sec'  => '',
        // Square (alternate processor for the Store)
        'square_mode'              => 'sandbox',
        'square_sandbox_token'     => '',
        'square_sandbox_location'  => '',
        'square_prod_token'        => '',
        'square_prod_location'     => '',
        'square_webhook_key'       => '',
        // Store (Beta) sale notifications to the artist/admin
        'store_notify'             => 1,
        'store_notify_email'       => '',
        // Store (Beta) tax/VAT — percent applied to the (discounted) item subtotal; 0 = off
        'store_tax_rate'           => 0,
        'store_tax_label'          => 'Tax',
        // Store (Beta) demo checkout — orders complete WITHOUT payment (testing)
        'store_demo'               => 0,
        // Store (Beta) automatic abandoned-cart reminder
        'store_cart_nudge'         => 0,
        'store_cart_nudge_hours'   => 1,
        'store_cart_nudge_pct'     => 0,   // optional % comeback discount in the reminder; 0 = off
        // Store (Beta) announcement banner
        'store_banner_text'        => '',
        'store_banner_link'        => '',
        // Store (Beta) weekly low-stock digest to the artist/admin
        'store_lowstock_digest'    => 0,
        // Store (Beta) auto-email the waitlist the moment a sold-out product is restocked
        'store_waitlist_auto'      => 1,
        // Store (Beta) flat shipping by zone (Canada / USA / International)
        'store_ship_zones'         => 0,
        'store_pickup_enabled'     => 0,
        // Fan journey analytics — pageview + classified outbound-click tracking
        'journey_enabled'          => 0,
        // Central brain — shared secret for the read-only ?lmeg_brain=export endpoint (blank = off)
        'brain_token'              => '',
        'store_ship_ca'            => 0,
        'store_ship_us'            => 0,
        'store_ship_intl'          => 0,
        'store_ship_free_over'     => 0,   // free shipping when subtotal ≥ this (cents); 0 = off
        'store_ship_from'          => '',
        'member_cookie_days'       => 30,
        'magic_link_ttl_hours'     => 24,
        'default_post_access'      => 'free', // 'public' | 'free' | 'paid'
        'upgrade_heading'          => 'Get full access',
        'upgrade_message'          => 'This post is for paid members. Pick a plan to keep reading.',
        'soft_paywall_heading'     => 'Support what you love',
        'soft_paywall_message'     => 'This post is free to read — or if you value the work, becoming a paid member keeps it going.',
        'paywall_heading'          => 'Unlock ' . lmeg_community(),
        'paywall_premium_label'    => 'Get premium access',
        'paywall_unlock_label'     => 'Unlock',
        'logo_url'                 => '',   // URL to logo image shown above the card
        'logo_max_width'           => 200,  // max width in px
        'signup_success_message'   => 'Thank you for joining ' . lmeg_community(),
        'default_test_email'       => 'ian@portermedia.ca',
        'default_country'          => 'US',   // preselected phone/address country
        'languages'                => ['en'], // enabled consumer-facing languages
        'default_lang'             => 'en',
        'i18n'                     => [],     // ['fr' => ['form_heading'=>'…', …]]
        // Branded email template
        'email_template_enabled'   => 1,
        'email_footer_note'        => "You're receiving this because you joined " . lmeg_community() . ".",
        // Spotify analytics (Client Credentials — app-level, no user login)
        'spotify_client_id'        => '',
        'spotify_client_secret'    => '',
        'spotify_artist_id'        => '',
        // AI assistant (Anthropic)
        'ai_api_key'               => '',
        'ai_model'                 => 'claude-haiku-4-5-20251001',
        'ai_voice'                 => '',   // optional artist voice/tone notes for the AI composer
        // Instagram DM automation
        'ig_app_id'                => '',
        'ig_app_secret'            => '',
        'ig_page_token'            => '',
        'ig_account_id'            => '',
        'ig_verify_token'          => '',
        'ig_request_insights'      => 0,   // request instagram_manage_insights on connect (only after it's enabled on the Meta app)
        'tiktok_client_key'        => '',
        'tiktok_client_secret'     => '',
        'ig_story_reply'           => 'omg thank you for sharing!! 🙌 it means the world. mind if we repost it? reply YES and we\'ll tag you 💜',
        // Shopify shop connection (revenue attribution)
        'shopify_domain'           => '',   // e.g. loonymoonchildstore.myshopify.com
        'shopify_admin_token'      => '',   // Legacy static token (shpat_...) — optional
        'shopify_client_id'        => '',   // Dev-dashboard app Client ID (client credentials)
        'shopify_client_secret'    => '',   // Dev-dashboard app Client secret
        'attribution_window_days'  => 7,
        'utm_source'               => sanitize_title(lmeg_community()) ?: 'fanloop',
        // Front-end theming
        'color_primary'            => '#111111',
        'color_placeholder'        => '',   // input placeholder text; blank = muted card text
        'fields_transparent'       => 0,    // transparent, borderless email/phone fields
        'card_transparent'         => 0,    // transparent, borderless form card
        'color_primary_text'       => '#ffffff',
        'color_accent'             => '#3b82f6',
        'color_border'             => '',   // blank = default translucent black
        'color_card_bg'            => '',   // blank = default white
        'color_card_text'          => '',   // blank = default #1a1a1a
        'color_page_bg'            => '',   // blank = theme's background shows through
        'signin_heading'           => 'Sign in',
        'signin_message'           => "Enter your email and we'll send you a sign-in link.",
        'magic_link_subject'       => 'Your sign-in link for {site_name}',
        'magic_link_body'          => "Hi,\n\nClick to sign in:\n\n{magic_link}\n\nExpires in 24 hours. If you didn't request this, ignore this email.",
    ];
}

/**
 * Setting key → candidate config names. Shared, cross-site credentials can
 * be defined once in wp-config.php (as constants) or a .env file (see
 * lmeg_load_env_file) instead of being re-entered in each site's admin.
 * Config values always WIN over the stored DB option. Per-artist values
 * (spotify_artist_id, shopify_domain, from-addresses…) are deliberately
 * NOT here — those stay in the admin.
 */
function lmeg_env_map() {
    return [
        'spotify_client_id'       => ['LMEG_SPOTIFY_CLIENT_ID', 'SPOTIFY_CLIENT_ID'],
        'spotify_client_secret'   => ['LMEG_SPOTIFY_CLIENT_SECRET', 'SPOTIFY_CLIENT_SECRET'],
        'ai_api_key'              => ['LMEG_AI_API_KEY', 'ANTHROPIC_API_KEY'],
        'ai_model'                => ['LMEG_AI_MODEL'],
        'brevo_api_key'           => ['LMEG_BREVO_API_KEY', 'BREVO_API_KEY'],
        'twilio_account_sid'      => ['LMEG_TWILIO_ACCOUNT_SID', 'TWILIO_ACCOUNT_SID'],
        'twilio_auth_token'       => ['LMEG_TWILIO_AUTH_TOKEN', 'TWILIO_AUTH_TOKEN'],
        'twilio_from_number'      => ['LMEG_TWILIO_FROM_NUMBER'],
        'stripe_test_sk'          => ['LMEG_STRIPE_TEST_SK'],
        'stripe_test_pk'          => ['LMEG_STRIPE_TEST_PK'],
        'stripe_test_webhook_sec' => ['LMEG_STRIPE_TEST_WEBHOOK_SEC'],
        'stripe_live_sk'          => ['LMEG_STRIPE_LIVE_SK'],
        'stripe_live_pk'          => ['LMEG_STRIPE_LIVE_PK'],
        'stripe_live_webhook_sec' => ['LMEG_STRIPE_LIVE_WEBHOOK_SEC'],
        'square_sandbox_token'    => ['LMEG_SQUARE_SANDBOX_TOKEN'],
        'square_prod_token'       => ['LMEG_SQUARE_PROD_TOKEN'],
        'square_webhook_key'      => ['LMEG_SQUARE_WEBHOOK_KEY'],
        'ig_app_secret'           => ['LMEG_IG_APP_SECRET'],
        'ig_page_token'           => ['LMEG_IG_PAGE_TOKEN'],
        'shopify_admin_token'     => ['LMEG_SHOPIFY_ADMIN_TOKEN'],
        'shopify_client_id'       => ['LMEG_SHOPIFY_CLIENT_ID'],
        'shopify_client_secret'   => ['LMEG_SHOPIFY_CLIENT_SECRET'],
    ];
}

/**
 * Resolve one config-backed value from constants or environment.
 * Returns null when nothing is set in config (so the DB value stands).
 */
function lmeg_env_value($setting_key) {
    $names = lmeg_env_map()[$setting_key] ?? [];
    foreach ($names as $name) {
        if (defined($name) && constant($name) !== '') return constant($name);
        $env = getenv($name);
        if ($env !== false && $env !== '') return $env;
    }
    return null;
}

/**
 * Which setting keys are currently being supplied by config (for the admin
 * UI to lock those fields).
 */
function lmeg_env_managed_keys() {
    $keys = [];
    foreach (array_keys(lmeg_env_map()) as $k) {
        if (lmeg_env_value($k) !== null) $keys[] = $k;
    }
    return $keys;
}

/**
 * Remember an expensive admin-dashboard read for $ttl seconds. Read-only stat
 * caching: use ONLY where a few minutes of staleness is fine (headline counts,
 * revenue totals, aggregate breakdowns) — never for money math or writes.
 * The computed value is wrapped so a legitimately-cached 0/''/[]/false is not
 * mistaken for a cache miss. Bypass with ?lmeg_fresh=1 (admins) to force a recompute.
 */
function lmeg_stat_cache($key, $ttl, callable $compute) {
    $full = 'lmeg_stat_' . $key;
    if (empty($_GET['lmeg_fresh'])) {
        $hit = get_transient($full);
        if (is_array($hit) && array_key_exists('v', $hit)) return $hit['v'];
    }
    $val = $compute();
    set_transient($full, ['v' => $val], max(1, (int) $ttl));
    return $val;
}

function lmeg_get_settings() {
    $opts = wp_parse_args(get_option(LMEG_OPTION, []), lmeg_default_settings());
    // Overlay config-backed credentials — constants/.env win over the DB.
    foreach (array_keys(lmeg_env_map()) as $key) {
        $v = lmeg_env_value($key);
        if ($v !== null) $opts[$key] = $v;
    }
    return $opts;
}

/**
 * Whether this WordPress DB can actually STORE 4-byte UTF-8 (emoji).
 *
 * Checks the real charset of the options table's value column — NOT
 * $wpdb->charset, which WordPress upgrades to "utf8mb4" for the connection
 * whenever the server supports it, even when the underlying column is still
 * utf8mb3 (a legacy DB with DB_CHARSET='utf8'). Result is cached per request.
 */
function lmeg_db_supports_utf8mb4() {
    static $cap = null;
    if ($cap !== null) return $cap;
    global $wpdb;
    $col = $wpdb->get_row("SHOW FULL COLUMNS FROM {$wpdb->options} WHERE Field = 'option_value'");
    // Default to true (assume emoji-capable) if we can't determine it, so healthy
    // utf8mb4 sites never strip; only strip when the column is provably not mb4.
    $cap = ($col && !empty($col->Collation)) ? (stripos((string) $col->Collation, 'utf8mb4') !== false) : true;
    return $cap;
}

/**
 * Make a value safe to persist on databases that can't hold 4-byte UTF-8.
 *
 * On a utf8/utf8mb3 database, WordPress silently refuses to write any string
 * containing a 4-byte character ("Could not perform query because it contains
 * invalid data") — so a single emoji anywhere in a saved option/array makes the
 * WHOLE write fail, with no visible error. That's what broke settings saves on
 * hosts still using utf8mb3. This strips astral-plane characters (emoji, etc.)
 * ONLY when the DB can't store them; on utf8mb4 installs the value is returned
 * unchanged so emoji are preserved. Recurses into arrays.
 */
function lmeg_db_safe_deep($value) {
    if (lmeg_db_supports_utf8mb4()) return $value;
    if (is_array($value)) {
        foreach ($value as $k => $v) { $value[$k] = lmeg_db_safe_deep($v); }
        return $value;
    }
    if (is_string($value) && $value !== '') {
        $stripped = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $value);
        return ($stripped === null) ? $value : $stripped; // null = invalid UTF-8; keep original
    }
    return $value;
}

/* ---------------------------------------------------------------------------
 * White-label brand helpers.
 *
 * Fanloop is the PRODUCT (plugin/admin identity, fixed). Each artist sets their
 * own COMMUNITY name (fan-facing, e.g. "the LOONYBIN") and ARTIST name (email
 * sign-offs, AI persona). These read the raw option DIRECTLY — never
 * lmeg_get_settings() — so they're safe to call from inside
 * lmeg_default_settings() without recursion.
 * ------------------------------------------------------------------------- */
function lmeg_brand_raw($key, $fallback = '') {
    $opt = get_option(LMEG_OPTION);
    $v   = is_array($opt) ? trim((string) ($opt[$key] ?? '')) : '';
    return $v !== '' ? $v : $fallback;
}
/** Fan-facing community/list name — "the LOONYBIN". Falls back to the site name. */
function lmeg_community() { return lmeg_brand_raw('community_name', get_bloginfo('name') ?: 'the list'); }
/** The artist / act — "LOONY". Falls back to the site name. */
function lmeg_artist()    { return lmeg_brand_raw('artist_name', get_bloginfo('name')); }
/** The product itself. */
function lmeg_product()   { return 'Fanloop'; }

/** The artist's chosen default phone/address country (ISO-2), fallback US. */
function lmeg_default_country() {
    $iso = strtoupper((string) lmeg_brand_raw('default_country', 'US'));
    return preg_match('/^[A-Z]{2}$/', $iso) ? $iso : 'US';
}

/**
 * Neutralize CSV formula/DDE injection. A cell whose first character is one a
 * spreadsheet treats as a formula (= + - @, tab, CR) gets a leading apostrophe
 * so Excel/Sheets render it as literal text instead of executing it. Apply to
 * every value written with fputcsv in the exporters — fields like name/city/
 * referrer come from unauthenticated signups.
 */
function lmeg_csv_cell($v) {
    $v = (string) $v;
    if ($v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $v;
    }
    return $v;
}
/** The country list with a given ISO floated to the very top. */
function lmeg_countries_ordered($first_iso) {
    $first_iso = strtoupper((string) $first_iso);
    $top = null; $rest = [];
    foreach (lmeg_countries() as $c) {
        if ($c[0] === $first_iso && $top === null) $top = $c; else $rest[] = $c;
    }
    return $top ? array_merge([$top], $rest) : $rest;
}

/**
 * Forgiving hex sanitizer for the free-text color fields: accepts "#fd0d0d",
 * "fd0d0d", "FD0D0D", or 3-digit shorthand ("f00"). Returns '#rrggbb' lower-
 * cased, or '' if it isn't a hex color.
 */
function lmeg_sanitize_hex($v) {
    $v = strtolower(trim((string) wp_unslash($v)));
    if ($v === '') return '';
    $v = ltrim($v, '#');
    if (preg_match('/^[0-9a-f]{3}$/', $v)) $v = $v[0].$v[0].$v[1].$v[1].$v[2].$v[2];
    return preg_match('/^[0-9a-f]{6}$/', $v) ? '#' . $v : '';
}

/* ---------------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------------- */

/**
 * Render an ISO 3166-1 alpha-2 country code as its flag emoji.
 */
function lmeg_flag_emoji($iso) {
    $iso = strtoupper(trim((string) $iso));
    if (!preg_match('/^[A-Z]{2}$/', $iso)) {
        return '';
    }
    $base = 0x1F1E6 - ord('A');
    if (!function_exists('mb_chr')) {
        return $iso; // PHP < 7.2 fallback
    }
    return mb_chr($base + ord($iso[0])) . mb_chr($base + ord($iso[1]));
}

function lmeg_countries() {
    static $list = null;
    if ($list === null) {
        $list = include LMEG_PLUGIN_DIR . 'includes/countries.php';
    }
    return $list;
}

function lmeg_country_by_iso($iso) {
    $iso = strtoupper((string) $iso);
    foreach (lmeg_countries() as $c) {
        if ($c[0] === $iso) return $c;
    }
    return null;
}

/* ---------------------------------------------------------------------------
 * Unsubscribe — HMAC-signed per-subscriber tokens
 * ------------------------------------------------------------------------- */

function lmeg_get_secret() {
    $key = get_option('lmeg_secret_key', '');
    if (!$key) {
        $key = wp_generate_password(64, true, true);
        update_option('lmeg_secret_key', $key, false);
    }
    return $key;
}

function lmeg_unsub_token($subscriber_id, $contact) {
    return substr(
        hash_hmac('sha256', $subscriber_id . '|' . strtolower((string) $contact), lmeg_get_secret()),
        0,
        32
    );
}

function lmeg_verify_unsub_token($subscriber_id, $contact, $token) {
    return hash_equals(lmeg_unsub_token($subscriber_id, $contact), (string) $token);
}

function lmeg_unsub_url($subscriber_id, $contact) {
    return add_query_arg([
        'lmeg_unsubscribe' => 1,
        'u' => $subscriber_id,
        't' => lmeg_unsub_token($subscriber_id, $contact),
    ], home_url('/'));
}

add_action('init', 'lmeg_maybe_handle_unsubscribe');
function lmeg_maybe_handle_unsubscribe() {
    if (empty($_GET['lmeg_unsubscribe'])) return;

    $id    = absint($_GET['u'] ?? 0);
    $token = sanitize_text_field($_GET['t'] ?? '');

    if (!$id || !$token) {
        wp_die('Invalid unsubscribe link.', 'Unsubscribe', ['response' => 400]);
    }

    global $wpdb;
    $table = $wpdb->prefix . LMEG_TABLE;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT id, email, phone FROM $table WHERE id = %d",
        $id
    ));
    if (!$row) {
        wp_die('Subscription not found.', 'Unsubscribe', ['response' => 404]);
    }

    $contact = $row->email ?: $row->phone ?: '';
    if (!lmeg_verify_unsub_token($row->id, $contact, $token)) {
        wp_die('Invalid unsubscribe link.', 'Unsubscribe', ['response' => 403]);
    }

    $wpdb->update($table, ['unsubscribed_at' => current_time('mysql')], ['id' => $row->id]);

    $masked = $contact;
    if ($row->email) {
        $parts = explode('@', $contact, 2);
        $masked = substr($parts[0], 0, 2) . '…@' . ($parts[1] ?? '');
    } elseif ($row->phone) {
        $masked = '…' . substr($contact, -4);
    }

    wp_die(
        '<h1 style="font-family:sans-serif">You\'re unsubscribed</h1>' .
        '<p style="font-family:sans-serif">We won\'t send anything else to <strong>' . esc_html($masked) . '</strong>.</p>' .
        '<p style="font-family:sans-serif"><a href="' . esc_url(home_url('/')) . '">← Back to ' . esc_html(get_bloginfo('name')) . '</a></p>',
        'Unsubscribed',
        ['response' => 200]
    );
}

/* ---------------------------------------------------------------------------
 * Open + click tracking
 * ------------------------------------------------------------------------- */

function lmeg_track_token($broadcast_id, $subscriber_id, $type, $url = '', $source = 'broadcast', $ref = 0) {
    // Click tokens bind the destination URL into the HMAC so the redirect
    // endpoint can't be repurposed as an open redirect (swapping ?u= for a
    // phishing URL invalidates the signature). Source + ref let welcome and
    // sequence-step emails be tracked distinctly from broadcasts.
    return substr(
        hash_hmac('sha256', $broadcast_id . '|' . $subscriber_id . '|' . $type . '|' . $url . '|' . $source . '|' . $ref, lmeg_get_secret()),
        0,
        16
    );
}

function lmeg_verify_track_token($broadcast_id, $subscriber_id, $type, $token, $url = '', $source = 'broadcast', $ref = 0) {
    return hash_equals(lmeg_track_token($broadcast_id, $subscriber_id, $type, $url, $source, $ref), (string) $token);
}

function lmeg_track_open_url($broadcast_id, $subscriber_id, $source = 'broadcast', $ref = 0) {
    return add_query_arg([
        'lmeg_track' => 'open',
        'b' => $broadcast_id,
        's' => $subscriber_id,
        'src' => $source,
        'ref' => (int) $ref,
        't' => lmeg_track_token($broadcast_id, $subscriber_id, 'open', '', $source, $ref),
    ], home_url('/'));
}

function lmeg_track_click_url($broadcast_id, $subscriber_id, $target_url, $source = 'broadcast', $ref = 0) {
    return add_query_arg([
        'lmeg_track' => 'click',
        'b' => $broadcast_id,
        's' => $subscriber_id,
        'src' => $source,
        'ref' => (int) $ref,
        't' => lmeg_track_token($broadcast_id, $subscriber_id, 'click', $target_url, $source, $ref),
        'u' => rawurlencode($target_url),
    ], home_url('/'));
}

add_action('init', 'lmeg_maybe_handle_track');
function lmeg_maybe_handle_track() {
    if (empty($_GET['lmeg_track'])) return;
    $type          = $_GET['lmeg_track'] === 'click' ? 'click' : 'open';
    $broadcast_id  = absint($_GET['b'] ?? 0);
    $subscriber_id = absint($_GET['s'] ?? 0);
    $token         = sanitize_text_field($_GET['t'] ?? '');
    $source        = in_array($_GET['src'] ?? 'broadcast', ['broadcast', 'welcome', 'sequence'], true) ? $_GET['src'] : 'broadcast';
    $ref           = absint($_GET['ref'] ?? 0);

    // Silently reject invalid, but always finish the request nicely so a
    // failed pixel doesn't leave a broken image in the email client.
    $click_url = $type === 'click' && isset($_GET['u']) ? rawurldecode((string) $_GET['u']) : '';
    // Non-broadcast sources have subscriber but broadcast_id 0.
    $valid = $subscriber_id
        && lmeg_verify_track_token($broadcast_id, $subscriber_id, $type, $token, $type === 'click' ? $click_url : '', $source, $ref);

    // Replay cap — a leaked pixel/click URL can't be hammered into event bloat.
    if ($valid && !lmeg_track_event_allowed($broadcast_id . '-' . $source . '-' . $ref, $subscriber_id, $type)) {
        $valid = false;
    }

    if ($valid) {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'lmeg_broadcast_events', [
            'broadcast_id'  => $broadcast_id,
            'subscriber_id' => $subscriber_id,
            'event_type'    => $type,
            'source'        => $source,
            'source_ref'    => $ref,
            'url'           => $type === 'click' ? substr((string) ($_GET['u'] ?? ''), 0, 500) : null,
            'ip'            => substr($_SERVER['REMOTE_ADDR']    ?? '', 0, 45),
            'user_agent'    => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
            'created_at'    => current_time('mysql'),
        ]);

        // Only broadcasts have a per-recipient log row to stamp.
        if ($source === 'broadcast' && $broadcast_id) {
            $log_tbl = $wpdb->prefix . 'lmeg_broadcast_log';
            $col     = $type === 'click' ? 'first_clicked_at' : 'opened_at';
            $wpdb->query($wpdb->prepare(
                "UPDATE $log_tbl SET $col = COALESCE($col, %s) WHERE broadcast_id = %d AND subscriber_id = %d",
                current_time('mysql'), $broadcast_id, $subscriber_id
            ));
        }
    }

    if ($type === 'click') {
        // Only follow the destination when the token (which binds the URL)
        // verified — otherwise this endpoint would be an open redirect.
        // wp_redirect (not _safe_) is correct here: destinations are external
        // (Spotify, Shopify…) and the HMAC already guarantees integrity.
        if ($valid && $click_url) {
            wp_redirect(esc_url_raw($click_url), 302);
        } else {
            wp_safe_redirect(home_url('/'));
        }
        exit;
    }

    // Serve a transparent 1x1 GIF for opens.
    nocache_headers();
    header('Content-Type: image/gif');
    header('Content-Length: 43');
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    exit;
}

/* ---------------------------------------------------------------------------
 * Merge tags — substitute {email}, {phone}, {city}, {country}, etc.
 * ------------------------------------------------------------------------- */

function lmeg_merge_tag_map($sub) {
    if (!is_object($sub)) $sub = (object) $sub;
    return [
        '{email}'       => (string) ($sub->email ?? ''),
        '{phone}'       => (string) ($sub->phone ?? ''),
        '{street}'      => (string) ($sub->street ?? ''),
        '{city}'        => (string) ($sub->city ?? ''),
        '{region}'      => (string) ($sub->region ?? ''),
        '{postal_code}' => (string) ($sub->postal_code ?? ''),
        '{country}'     => (string) ($sub->country ?? ''),
        '{site_name}'   => (string) get_bloginfo('name'),
        '{site_url}'    => (string) home_url('/'),
        // Prefer the stored first name; fall back to the email local part.
        '{name}'        => !empty($sub->first_name)
            ? (string) $sub->first_name
            : (!empty($sub->email)
                ? (string) explode('@', $sub->email)[0]
                : (string) ($sub->phone ?? 'friend')),
        '{unique_code}'   => (!empty($sub->id) && function_exists('lmeg_get_fan_code'))
            ? (string) lmeg_get_fan_code($sub->id) : '',
        '{referral_link}' => (!empty($sub->id) && function_exists('lmeg_referral_url'))
            ? (string) lmeg_referral_url($sub->id) : (string) home_url('/'),
        // Abandoned-cart recovery link — the fan's most recent un-recovered
        // Shopify checkout. Empty (falls back to store) if none pending.
        '{cart_url}'      => (!empty($sub->id) && function_exists('lmeg_fan_cart_url'))
            ? (string) lmeg_fan_cart_url($sub->id) : '',
        // Personalized one-tap contest entry link (newest open contest). Signs
        // the fan in and enters them with a single click.
        '{contest_link}'  => (!empty($sub->id) && function_exists('lmeg_contest_link_for'))
            ? (string) lmeg_contest_link_for($sub->id) : (string) home_url('/'),
    ];
}

function lmeg_render_merge_tags($text, $sub) {
    if ($text === null || $text === '') return $text;
    // Parameterized {contest_link:ID} — target a SPECIFIC contest (bare
    // {contest_link} still resolves to the newest open one). Always replace it,
    // even without a real subscriber (e.g. a test send to a non-subscriber) —
    // otherwise the literal "{contest_link:2}" ships in the email and an email
    // click-tracker (Brevo) wraps that non-URL and produces a broken link.
    if (strpos($text, '{contest_link:') !== false && function_exists('lmeg_contest_enter_url')) {
        $text = preg_replace_callback('/\{contest_link:(\d+)\}/', function ($m) use ($sub) {
            $sid = !empty($sub->id) ? (int) $sub->id : 0;
            return $sid ? lmeg_contest_enter_url((int) $m[1], $sid) : home_url('/');
        }, (string) $text);
    }
    $map = lmeg_merge_tag_map($sub);
    return str_replace(array_keys($map), array_values($map), (string) $text);
}

/* ---------------------------------------------------------------------------
 * Welcome email — auto-send after a fresh signup with an email
 * ------------------------------------------------------------------------- */

add_action('lmeg_subscriber_created', 'lmeg_maybe_send_welcome', 10, 1);
function lmeg_maybe_send_welcome($subscriber_id) {
    $s = lmeg_get_settings();
    if (empty($s['welcome_enabled'])) return;

    global $wpdb;
    $sub = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}" . LMEG_TABLE . " WHERE id = %d",
        $subscriber_id
    ));
    if (!$sub || !$sub->email || $sub->welcome_sent_at) return;
    // Double opt-in: hold the welcome until they confirm (the confirm handler
    // re-invokes this).
    if (!empty($s['double_optin']) && empty($sub->confirmed_at)) return;

    // Render in the fan's saved language (falls back to base copy).
    $flang = function_exists('lmeg_scopy') ? (!empty($sub->lang) ? $sub->lang : null) : null;
    $wsub  = function_exists('lmeg_scopy') ? lmeg_scopy('welcome_subject', $flang) : ($s['welcome_subject'] ?? '');
    $wbody = function_exists('lmeg_scopy') ? lmeg_scopy('welcome_body', $flang)    : ($s['welcome_body'] ?? '');
    $subject = lmeg_render_merge_tags($wsub ?: 'Welcome', $sub);
    $body    = lmeg_render_merge_tags($wbody ?: '', $sub);

    if (function_exists('lmeg_email_send')) {
        list($text, $html) = lmeg_build_email_with_footer($body, lmeg_unsub_url($sub->id, $sub->email));
        // Track opens/clicks for the welcome email (source='welcome').
        if (function_exists('lmeg_apply_tracking')) {
            $html = lmeg_apply_tracking($html, 0, (int) $sub->id, 'welcome', 0);
        }
        $result = lmeg_email_send($sub->email, $subject, $text, $html);
        if (!is_wp_error($result)) {
            $wpdb->update($wpdb->prefix . LMEG_TABLE,
                ['welcome_sent_at' => current_time('mysql')],
                ['id' => $sub->id]
            );
        }
    }
}

/* ---------------------------------------------------------------------------
 * RSS feed + REST API gating
 * ------------------------------------------------------------------------- */

function lmeg_feed_teaser() {
    $s   = lmeg_get_settings();
    $msg = !empty($s['feed_teaser_text']) ? $s['feed_teaser_text'] : 'This post is for subscribers.';
    $url = get_permalink();
    return '<p>' . esc_html($msg) . ' <a href="' . esc_url($url) . '">Read on the site →</a></p>';
}

add_filter('the_content_feed', 'lmeg_filter_feed_content', 999);
add_filter('the_excerpt_rss',  'lmeg_filter_feed_excerpt', 999);
function lmeg_filter_feed_content($content) {
    if (!is_feed()) return $content;
    $s = lmeg_get_settings();
    if (empty($s['gate_single_posts'])) return $content;
    return lmeg_feed_teaser();
}
function lmeg_filter_feed_excerpt($excerpt) {
    if (!is_feed()) return $excerpt;
    $s = lmeg_get_settings();
    if (empty($s['gate_single_posts'])) return $excerpt;
    return wp_strip_all_tags(lmeg_feed_teaser());
}

add_filter('rest_prepare_post', 'lmeg_filter_rest_post', 10, 2);
function lmeg_filter_rest_post($response, $post) {
    if (current_user_can('edit_posts')) return $response;
    $s = lmeg_get_settings();
    if (empty($s['gate_single_posts'])) return $response;

    $data = $response->get_data();
    if (isset($data['content'])) {
        $teaser = lmeg_feed_teaser();
        $data['content']['rendered']  = $teaser;
        $data['content']['protected'] = true;
    }
    if (isset($data['excerpt'])) {
        $data['excerpt']['rendered'] = wp_strip_all_tags(lmeg_feed_teaser());
    }
    $response->set_data($data);
    return $response;
}

/* ---------------------------------------------------------------------------
 * Front-end gate
 * ------------------------------------------------------------------------- */

/**
 * Decide what to do on the current request:
 *   'ok'            → render post normally (public / valid member)
 *   'needs_signup'  → render the email opt-in gate form
 *   'needs_upgrade' → render the upgrade CTA (member exists, tier not paid)
 *   false           → not a gatable page
 */
function lmeg_gate_decision() {
    $s = lmeg_get_settings();
    if (current_user_can('edit_posts')) return 'ok';

    $on_single = is_singular('post');
    $on_index  = is_home() || is_post_type_archive('post');

    if ($on_single && !empty($s['gate_single_posts'])) {
        return lmeg_check_post_access(get_the_ID());
    }
    if ($on_index && !empty($s['gate_blog_index'])) {
        // Index gating is signup-only for now; member level not checked here.
        return lmeg_is_unlocked_or_member() ? 'ok' : 'needs_signup';
    }
    return false;
}

function lmeg_is_unlocked_or_member() {
    if (!empty($_COOKIE[LMEG_COOKIE])) return true;
    if (lmeg_current_member())          return true;
    return false;
}

// Legacy alias — some callers still use these.
function lmeg_should_gate() {
    $d = lmeg_gate_decision();
    return $d !== false && $d !== 'ok';
}
function lmeg_is_unlocked() {
    return lmeg_is_unlocked_or_member();
}

add_filter('template_include', 'lmeg_template_include', 100);
function lmeg_template_include($template) {
    $d = lmeg_gate_decision();
    if ($d === false || $d === 'ok') return $template;
    return LMEG_PLUGIN_DIR . 'templates/gate.php';
}

// Add a body class when the gate template is active, so `body.lmeg-page-bg`
// can pick up the page-background color setting.
add_filter('body_class', 'lmeg_body_class');
function lmeg_body_class($classes) {
    $d = lmeg_gate_decision();
    if ($d && $d !== 'ok') {
        $classes[] = 'lmeg-page-bg';
    }
    return $classes;
}

add_filter('the_content', 'lmeg_filter_content', 999);
function lmeg_filter_content($content) {
    $d = lmeg_gate_decision();
    if ($d === false || $d === 'ok') return $content;

    $post_id = get_the_ID();
    $access  = $post_id ? lmeg_post_access_level($post_id) : 'free';

    // Paid / soft-paid posts use the unified tier-first paywall regardless
    // of whether the reader is a non-member or a free member.
    if ($access === 'paid' || $access === 'soft-paid' || (is_array($access) && $access[0] === 'tier')) {
        return lmeg_paywall_html($post_id);
    }

    // Free posts fall through to the classic email opt-in form.
    if ($d === 'needs_upgrade') return lmeg_upgrade_html($post_id);
    return lmeg_render_form();
}

/**
 * Render the opt-in form. Used by templates/gate.php and the_content filter.
 */
function lmeg_render_form() {
    $s         = lmeg_get_settings();
    $post_id   = get_the_ID() ?: 0;
    $nonce     = wp_create_nonce('lmeg_submit');
    $action    = esc_url(admin_url('admin-post.php'));
    $countries = lmeg_countries_ordered(lmeg_default_country());
    $field     = 'lmeg-' . $post_id;

    ob_start();
    ?>
    <div class="lmeg-gate" role="region" aria-label="Unlock content">
        <div class="lmeg-gate-inner">
            <?php echo lmeg_lang_switcher(); ?>
            <h3 class="lmeg-heading"><?php echo esc_html(lmeg_scopy('form_heading')); ?></h3>
            <p class="lmeg-message"><?php echo esc_html(lmeg_scopy('form_message')); ?></p>

            <form class="lmeg-form" method="post" action="<?php echo $action; ?>" novalidate>
                <input type="hidden" name="action"        value="lmeg_submit" />
                <input type="hidden" name="_wpnonce"      value="<?php echo esc_attr($nonce); ?>" />
                <input type="hidden" name="post_id"       value="<?php echo esc_attr($post_id); ?>" />
                <input type="hidden" name="redirect"      value="<?php echo esc_url(get_permalink($post_id) ?: home_url('/')); ?>" />
                <input type="hidden" name="contact_type"  value="email" />
                <input type="hidden" name="phone_country_iso" value="<?php echo esc_attr(lmeg_default_country()); ?>" />
                <input type="hidden" name="lmeg_lang"      value="<?php echo esc_attr(lmeg_detect_lang() ?: lmeg_current_lang()); ?>" />

                <div class="lmeg-tabs" role="tablist" aria-label="Contact method">
                    <button type="button" class="lmeg-tab is-active" role="tab" aria-selected="true"  data-channel="email"><?php echo esc_html(lmeg_t('email')); ?></button>
                    <button type="button" class="lmeg-tab"           role="tab" aria-selected="false" data-channel="phone"><?php echo esc_html(lmeg_t('phone')); ?></button>
                </div>

                <div class="lmeg-hp-wrap" aria-hidden="true">
                    <label>Leave this empty<input type="text" name="lmeg_hp" value="" tabindex="-1" autocomplete="off" /></label>
                </div>

                <!-- Email -->
                <div class="lmeg-field lmeg-field-email">
                    <label class="lmeg-label" for="<?php echo esc_attr($field); ?>-email">Email</label>
                    <input type="email" id="<?php echo esc_attr($field); ?>-email" name="email" required autocomplete="email"
                           placeholder="you@example.com" class="lmeg-input" />
                </div>

                <!-- Phone -->
                <div class="lmeg-field lmeg-field-phone" hidden>
                    <label class="lmeg-label" for="<?php echo esc_attr($field); ?>-phone">Phone</label>
                    <div class="lmeg-phone-row">
                        <select name="phone_country" class="lmeg-select" aria-label="Country">
                            <?php foreach ($countries as $c) :
                                $selected = ($c[0] === lmeg_default_country()) ? ' selected' : '';
                            ?>
                                <option value="<?php echo esc_attr($c[0]); ?>" data-dial="<?php echo esc_attr($c[2]); ?>"<?php echo $selected; ?>>
                                    <?php echo esc_html(lmeg_flag_emoji($c[0]) . ' ' . $c[1] . ' (+' . $c[2] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span class="lmeg-dial" aria-hidden="true">+1</span>
                        <input type="tel" id="<?php echo esc_attr($field); ?>-phone" name="phone" inputmode="tel"
                               placeholder="555 123 4567" class="lmeg-input" autocomplete="tel-national" />
                    </div>
                </div>

                <?php if (!empty($s['enable_address'])) : ?>
                    <button type="button" class="lmeg-address-toggle" aria-expanded="false">Add address info</button>
                    <div class="lmeg-address-block" hidden>
                        <?php if (!empty($s['address_message'])) : ?>
                            <p class="lmeg-address-message"><?php echo esc_html(lmeg_scopy('address_message')); ?></p>
                        <?php endif; ?>
                        <?php $req = !empty($s['address_required']) ? 'required' : ''; ?>
                        <div class="lmeg-field lmeg-field-street">
                            <label class="lmeg-label">Street</label>
                            <input type="text" name="street" class="lmeg-input" autocomplete="street-address" <?php echo $req; ?> />
                        </div>
                        <div class="lmeg-field">
                            <label class="lmeg-label">City</label>
                            <input type="text" name="city" class="lmeg-input" autocomplete="address-level2" <?php echo $req; ?> />
                        </div>
                        <div class="lmeg-field">
                            <label class="lmeg-label">Province / State</label>
                            <input type="text" name="region" class="lmeg-input" autocomplete="address-level1" <?php echo $req; ?> />
                        </div>
                        <div class="lmeg-field">
                            <label class="lmeg-label">Postal / ZIP</label>
                            <input type="text" name="postal_code" class="lmeg-input" autocomplete="postal-code" <?php echo $req; ?> />
                        </div>
                        <div class="lmeg-field lmeg-field-country-addr">
                            <label class="lmeg-label">Country</label>
                            <select name="address_country" class="lmeg-select" <?php echo $req; ?>>
                                <option value="">Select…</option>
                                <?php foreach ($countries as $c) : ?>
                                    <option value="<?php echo esc_attr($c[0]); ?>"><?php echo esc_html(lmeg_flag_emoji($c[0]) . ' ' . $c[1]); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                <?php endif; ?>

                <button type="submit" class="lmeg-button"><?php echo esc_html(lmeg_scopy('button_text')); ?></button>
                <p class="lmeg-consent"><?php echo esc_html(lmeg_scopy('consent_text')); ?></p>
            </form>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/* ---------------------------------------------------------------------------
 * Form handler
 * ------------------------------------------------------------------------- */

add_action('admin_post_nopriv_lmeg_submit', 'lmeg_handle_submit');
add_action('admin_post_lmeg_submit',         'lmeg_handle_submit');
function lmeg_handle_submit() {
    // Lock the render language to the fan's choice from the form, so the new
    // subscriber row (and the welcome email) is stamped with their language.
    if (!empty($_POST['lmeg_lang']) && function_exists('lmeg_lang_override')) {
        lmeg_lang_override(sanitize_key(wp_unslash($_POST['lmeg_lang'])));
    }
    $posted_email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';

    // Nonce: normally required, BUT full-page caching (very common on WP hosts)
    // serves a single cached nonce to every visitor, and nonces expire in ~24h.
    // Once stale, every genuine signup would 403 here and vanish with no record
    // — a prime cause of "certain emails never got added". A public opt-in is
    // not a CSRF-sensitive action, so on a bad/missing nonce we log it and keep
    // going; the honeypot + per-IP rate limit remain the spam guards. Watch the
    // reject log (Subscribers page) for 'bad_nonce' to confirm caching is at play.
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'lmeg_submit')) {
        if (function_exists('lmeg_log_signup_reject')) lmeg_log_signup_reject('bad_nonce', $posted_email);
    }

    $redirect = isset($_POST['redirect']) ? esc_url_raw(wp_unslash($_POST['redirect'])) : home_url('/');
    $after    = isset($_POST['lmeg_after']) ? sanitize_text_field(wp_unslash($_POST['lmeg_after'])) : '';

    // Honeypot — silently accept and redirect. (Logged so we can tell a real
    // bot from a browser/password-manager autofilling the hidden field.)
    if (!empty($_POST['lmeg_hp'])) {
        if (function_exists('lmeg_log_signup_reject')) lmeg_log_signup_reject('honeypot', $posted_email);
        lmeg_set_cookie();
        wp_safe_redirect($redirect);
        exit;
    }

    // Rate limit per network — stops scripted signup floods (and the Brevo
    // quota burn from welcome emails they'd trigger).
    lmeg_guard_signup($posted_email);

    // Fast path: existing member clicking a tier button. The paywall
    // doesn't render an email input for signed-in members, so there's
    // nothing to validate — go straight to Stripe.
    $existing_member = function_exists('lmeg_current_member') ? lmeg_current_member() : null;
    if ($existing_member && strpos($after, 'checkout:') === 0 && function_exists('lmeg_stripe_create_checkout')) {
        $parts    = explode(':', $after);
        $tier_id  = isset($parts[1]) ? (int) $parts[1] : 0;
        $interval = isset($parts[2]) && $parts[2] === 'annual' ? 'annual' : 'monthly';
        $tier     = $tier_id ? lmeg_tier($tier_id) : null;
        if (!$tier) {
            wp_die('Tier not found. Configure at Fanloop → Tiers (Paid).', 'Checkout error', ['response' => 400, 'back_link' => true]);
        }
        $session = lmeg_stripe_create_checkout($existing_member, $tier, $interval);
        if (is_wp_error($session)) {
            wp_die('Stripe checkout failed: ' . esc_html($session->get_error_message()) . '<br><br>Common causes: (1) Stripe test/live keys missing or wrong mode in Settings, (2) tier is missing its Stripe price ID (e.g. price_XXXXX) for the monthly or annual button clicked.',
                'Checkout error', ['response' => 500, 'back_link' => true]);
        }
        if (empty($session['url'])) {
            wp_die('Stripe returned no checkout URL. Check the raw Stripe response in your dashboard → Developers → Logs.', 'Checkout error', ['response' => 500, 'back_link' => true]);
        }
        wp_redirect(esc_url_raw($session['url']));
        exit;
    }

    // Fast path: existing member submitting the plain "free" button (or
    // anything else) — just bounce them back, they already have access. But if
    // the form was a contest entry, enter them first (no re-signup needed).
    if ($existing_member && $after === 'free') {
        if (!empty($_POST['lmeg_contest_join']) && function_exists('lmeg_contest_enter_subscriber')) {
            lmeg_contest_enter_subscriber((int) $existing_member->id, (int) $_POST['lmeg_contest_join']);
        }
        if (!empty($_POST['lmeg_tour_notify']) && function_exists('lmeg_tour_notify_tag')) {
            lmeg_tour_notify_tag((int) $existing_member->id, (int) $_POST['lmeg_tour_notify']);
        }
        wp_safe_redirect($redirect);
        exit;
    }

    $type = in_array($_POST['contact_type'] ?? 'email', ['email', 'phone'], true)
        ? $_POST['contact_type'] : 'email';

    $email = '';
    $phone = '';
    $phone_country = '';

    if ($type === 'email') {
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        if (!is_email($email)) {
            if (function_exists('lmeg_log_signup_reject')) lmeg_log_signup_reject('invalid_email', $email);
            wp_die('Please enter a valid email address.', 'Invalid email', [
                'response' => 400, 'back_link' => true,
            ]);
        }
        if (!lmeg_email_domain_ok($email)) {
            if (function_exists('lmeg_log_signup_reject')) lmeg_log_signup_reject('domain_rejected', $email);
            wp_die('Please enter a valid email address.', 'Invalid email', [
                'response' => 400, 'back_link' => true,
            ]);
        }
    } else {
        $iso  = strtoupper(sanitize_text_field(wp_unslash($_POST['phone_country'] ?? '')));
        $c    = lmeg_country_by_iso($iso);
        $raw  = preg_replace('/[^\d]/', '', wp_unslash($_POST['phone'] ?? ''));
        if (!$c || strlen($raw) < 6) {
            wp_die('Please enter a valid phone number.', 'Invalid phone', [
                'response' => 400, 'back_link' => true,
            ]);
        }
        $phone = '+' . $c[2] . ltrim($raw, '0');
        $phone_country = $iso;
    }

    $address_iso = strtoupper(sanitize_text_field(wp_unslash($_POST['address_country'] ?? '')));
    $address_iso = preg_match('/^[A-Z]{2}$/', $address_iso) ? $address_iso : '';
    // Country precedence: phone-country > address-country > IP geolocation.
    $country = $phone_country ?: $address_iso;
    if (!$country && function_exists('lmeg_geo_country_current_request')) {
        $country = lmeg_geo_country_current_request();
    }

    $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;

    lmeg_store_subscriber([
        'contact_type' => $type,
        'email'        => $email ?: null,
        'phone'        => $phone ?: null,
        'country'      => $country ?: null,
        'street'       => sanitize_text_field(wp_unslash($_POST['street'] ?? '')) ?: null,
        'city'         => sanitize_text_field(wp_unslash($_POST['city'] ?? '')) ?: null,
        'region'       => sanitize_text_field(wp_unslash($_POST['region'] ?? '')) ?: null,
        'postal_code'  => sanitize_text_field(wp_unslash($_POST['postal_code'] ?? '')) ?: null,
        'post_id'      => $post_id ?: null,
    ]);

    lmeg_set_cookie();

    // Drop a signed member cookie so the fresh signup counts as a free
    // member on the next request. Also grab the row for post-signup routing.
    $found = null;
    if ($email || $phone) {
        global $wpdb;
        $col   = $email ? 'email' : 'phone';
        $val   = $email ?: $phone;
        $found = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}" . LMEG_TABLE . " WHERE $col = %s",
            $val
        ));
        if ($found) lmeg_set_member_cookie($found->id, (int) $found->member_tier_id);
    }

    // Confirmation state: with double opt-in ON, a fresh email signup stays
    // unconfirmed (excluded from broadcasts/sequences) until they tap the
    // confirm link; otherwise they're confirmed on the spot.
    if ($found && empty($found->confirmed_at)) {
        global $wpdb;
        $s_conf = lmeg_get_settings();
        if (!empty($s_conf['double_optin']) && !empty($found->email) && function_exists('lmeg_send_confirm_email')) {
            lmeg_send_confirm_email($found);
        } else {
            $wpdb->update($wpdb->prefix . LMEG_TABLE, ['confirmed_at' => current_time('mysql')], ['id' => (int) $found->id]);
        }
    }

    // Source tagging: any signup form (bio page, release-drop "Notify me",
    // embedded forms) can pass lmeg_tags — a comma-separated list of tag slugs
    // — to record where this opt-in came from and power targeted broadcasts.
    if ($found && !empty($_POST['lmeg_tags']) && function_exists('lmeg_get_or_create_tag')) {
        $slugs = array_slice(array_filter(array_map('sanitize_title',
            explode(',', (string) wp_unslash($_POST['lmeg_tags'])))), 0, 8);
        foreach ($slugs as $slug) {
            $tag = lmeg_get_or_create_tag($slug, null, true);
            if ($tag && function_exists('lmeg_attach_tag')) {
                lmeg_attach_tag((int) $found->id, (int) $tag->id);
            }
        }
    }

    // Contest join — a signup form embedded in a contest (or a link carrying
    // lmeg_contest_join) enters the fan into that contest right after they join.
    if ($found && !empty($_POST['lmeg_contest_join']) && function_exists('lmeg_contest_enter_subscriber')) {
        lmeg_contest_enter_subscriber((int) $found->id, (int) $_POST['lmeg_contest_join']);
    }

    // Tour notify — a signup made from one date on the tour embed tags the fan
    // to that show, so the presale email goes to the room that asked for it.
    if ($found && !empty($_POST['lmeg_tour_notify']) && function_exists('lmeg_tour_notify_tag')) {
        lmeg_tour_notify_tag((int) $found->id, (int) $_POST['lmeg_tour_notify']);
    }

    // Honor lmeg_after intent: paywall form can request Stripe checkout or a
    // "start free" soft-grant right after the signup instead of the default redirect.
    $after = isset($_POST['lmeg_after']) ? sanitize_text_field(wp_unslash($_POST['lmeg_after'])) : '';
    if ($found && $after) {
        // Auto-grant a soft-paid post if that's what the visitor was on.
        if ($post_id && function_exists('lmeg_post_access_level') && lmeg_post_access_level($post_id) === 'soft-paid') {
            global $wpdb;
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->prefix}lmeg_soft_grants (subscriber_id, post_id, granted_at)
                 VALUES (%d, %d, %s)",
                (int) $found->id, (int) $post_id, current_time('mysql')
            ));
        }

        // Checkout intent — "checkout:<tier_id>:<interval>".
        if (strpos($after, 'checkout:') === 0 && function_exists('lmeg_stripe_create_checkout')) {
            $parts    = explode(':', $after);
            $tier_id  = isset($parts[1]) ? (int) $parts[1] : 0;
            $interval = isset($parts[2]) && $parts[2] === 'annual' ? 'annual' : 'monthly';
            $tier     = $tier_id ? lmeg_tier($tier_id) : null;
            if (!$tier) {
                wp_die('Tier not found. Configure at Fanloop → Tiers (Paid).', 'Checkout error', ['response' => 400, 'back_link' => true]);
            }
            $session = lmeg_stripe_create_checkout($found, $tier, $interval);
            if (is_wp_error($session)) {
                wp_die('Stripe checkout failed: ' . esc_html($session->get_error_message()) . '<br><br>Common causes: (1) Stripe test/live keys missing or wrong mode in Settings, (2) tier is missing its Stripe price ID for the button clicked (monthly vs annual).',
                    'Checkout error', ['response' => 500, 'back_link' => true]);
            }
            if (!empty($session['url'])) {
                wp_redirect(esc_url_raw($session['url']));
                exit;
            }
            wp_die('Stripe returned no checkout URL. Check Stripe dashboard → Developers → Logs.', 'Checkout error', ['response' => 500, 'back_link' => true]);
        }
    }

    wp_safe_redirect($redirect);
    exit;
}

function lmeg_store_subscriber($data) {
    global $wpdb;
    $table = $wpdb->prefix . LMEG_TABLE;

    // Dedupe by whichever contact value is present. An existing row that
    // had previously unsubscribed gets reactivated — actively re-submitting
    // the form is treated as a fresh opt-in.
    $row_id = null;
    if (!empty($data['email'])) {
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE email = %s", $data['email']));
        if ($existing) {
            $update = array_filter([
                'phone'       => $data['phone'],
                'country'     => $data['country'],
                'street'      => $data['street'],
                'city'        => $data['city'],
                'region'      => $data['region'],
                'postal_code' => $data['postal_code'],
            ], function ($v) { return $v !== null && $v !== ''; });
            $update['unsubscribed_at'] = null;
            $wpdb->update($table, $update, ['id' => $existing]);
            $row_id = (int) $existing;
        }
    }
    if (!$row_id && !empty($data['phone'])) {
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE phone = %s", $data['phone']));
        if ($existing) {
            $update = array_filter([
                'email'       => $data['email'],
                'country'     => $data['country'],
                'street'      => $data['street'],
                'city'        => $data['city'],
                'region'      => $data['region'],
                'postal_code' => $data['postal_code'],
            ], function ($v) { return $v !== null && $v !== ''; });
            $update['unsubscribed_at'] = null;
            $wpdb->update($table, $update, ['id' => $existing]);
            $row_id = (int) $existing;
        }
    }

    $is_new = false;
    if (!$row_id) {
        $wpdb->insert($table, [
            'contact_type' => $data['contact_type'],
            'email'        => $data['email'],
            'phone'        => $data['phone'],
            'country'      => $data['country'],
            'street'       => $data['street'],
            'city'         => $data['city'],
            'region'       => $data['region'],
            'postal_code'  => $data['postal_code'],
            'post_id'      => $data['post_id'],
            'ip'           => substr(function_exists('lmeg_client_ip') ? lmeg_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            'user_agent'   => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
            'referrer'     => substr($_SERVER['HTTP_REFERER'] ?? '', 0, 255),
            'lang'         => function_exists('lmeg_signup_lang') ? (lmeg_signup_lang() ?: null) : null,
            'created_at'   => current_time('mysql'),
        ]);
        $row_id = (int) $wpdb->insert_id;
        $is_new = true;
    }

    // Refresh auto-tags so the row's channel/country/has-address tags
    // always reflect the current shape of the data.
    if ($row_id) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $row_id));
        if ($row) lmeg_apply_auto_tags($row);
        if ($is_new) {
            // Welcome email + sequence enrollments hook off this.
            do_action('lmeg_subscriber_created', $row_id);
        }
    }
    return $row_id ? (int) $row_id : 0;
}

/**
 * Import a subscriber/fan CSV migrated from another platform.
 *
 * Unlike lmeg_store_subscriber(), this PRESERVES the original `ip` and
 * `created_at` from the file, so historical rows look exactly like natively
 * captured ones: the geo backfill cron then derives country/city/region from
 * the IP and the fan map / geography fill in on their own. It is SILENT — no
 * welcome emails and no sequence enrollments fire on import (a bulk import of
 * an existing list must never blast that list).
 *
 * A header row is required; columns are matched by common aliases. Minimum is
 * an email (or phone) column. Recognised: email, phone, first_name, ip,
 * created_at, country (2-letter ISO), city, region, postal_code,
 * unsubscribed_at. Dedupes by email then phone; existing rows only get their
 * empty ip/location backfilled. Optional $source_tag tags the whole batch
 * (e.g. "Halluci Nation") so it is easy to segment later.
 *
 * @return array ['imported','updated','skipped','errors'(array),'total','geo_pending']
 */
function lmeg_subscribers_import_csv($file, $source_tag = '') {
    global $wpdb;
    $table = $wpdb->prefix . LMEG_TABLE;
    $out = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [], 'total' => 0, 'geo_pending' => 0];

    // SILENCE the import: a tag attach normally enrolls the fan into sequences
    // (lmeg_enroll_on_tag on lmeg_tag_attached). We never fire the welcome hook
    // either. So importing a list sends nothing.
    remove_action('lmeg_tag_attached', 'lmeg_enroll_on_tag', 10);

    $fh = @fopen($file, 'r');
    if (!$fh) { $out['errors'][] = 'Could not open the uploaded file.'; return $out; }

    $header = fgetcsv($fh, 0, ',', '"', '\\');
    if (!$header) { $out['errors'][] = 'The file looks empty.'; fclose($fh); return $out; }

    $alias = [
        'email'           => ['email', 'e-mail', 'email_address', 'emailaddress', 'mail', 'contact_email'],
        'phone'           => ['phone', 'phone_number', 'phonenumber', 'mobile', 'mobile_phone', 'sms', 'cell', 'telephone'],
        'first_name'      => ['first_name', 'firstname', 'first', 'name', 'full_name', 'fullname'],
        'ip'              => ['ip', 'ip_address', 'ipaddress', 'ip_addr', 'remote_ip', 'client_ip', 'ipv4'],
        'created_at'      => ['created_at', 'created', 'created_on', 'createdon', 'signup_date', 'subscribed_at', 'date', 'date_added', 'date_created', 'timestamp', 'opt_in_date', 'optin_date', 'joined', 'joined_at', 'subscribe_date'],
        'country'         => ['country', 'country_code', 'country_iso'],
        'city'            => ['city', 'town'],
        'region'          => ['region', 'state', 'province', 'state_province'],
        'postal_code'     => ['postal_code', 'postal', 'zip', 'zip_code', 'zipcode', 'postcode'],
        'unsubscribed_at' => ['unsubscribed_at', 'unsubscribed', 'opt_out', 'optout', 'opted_out_at'],
    ];
    // Unicode-aware trim. A list pasted out of a web page, Word or Numbers
    // carries NO-BREAK SPACE (U+00A0) instead of a plain space, and plain
    // trim() leaves it attached — "fan@example.com\xC2\xA0" then fails
    // is_email() and the row is skipped, silently losing most of a list.
    // Also drops zero-width space / joiner and a mid-file BOM.
    $utrim = function ($v) {
        $s = (string) $v;
        $t = preg_replace('/^[\s\x{00A0}\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}]+|[\s\x{00A0}\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}]+$/u', '', $s);
        return $t === null ? trim($s) : $t; // preg_replace returns null on invalid UTF-8
    };
    // Normalise headers to snake form so "Created At", "user ip", "E-Mail" and
    // "Enter your email" all reduce to created_at / user_ip / e_mail / enter_your_email.
    $normh = function ($h) use ($utrim) {
        $h = strtolower($utrim(str_replace("\xEF\xBB\xBF", '', (string) $h)));
        return trim(preg_replace('/[^a-z0-9]+/', '_', $h), '_');
    };
    $col = [];
    foreach ($header as $i => $h) {
        $hn = $normh($h);
        if ($hn === '') continue;
        $field = null;
        // 1) exact alias match
        foreach ($alias as $f => $names) { if (in_array($hn, $names, true)) { $field = $f; break; } }
        // 2) fuzzy fallback for real-world headers like "enter your email" / "user ip".
        //    IP matches only a whole "ip" token so "zip"/"recipient" don't get grabbed.
        if ($field === null) {
            $tok = explode('_', $hn);
            if (strpos($hn, 'email') !== false || strpos($hn, 'e_mail') !== false) {
                $field = 'email';
            } elseif (strpos($hn, 'phone') !== false || strpos($hn, 'mobile') !== false || in_array('sms', $tok, true) || in_array('cell', $tok, true)) {
                $field = 'phone';
            } elseif (in_array('ip', $tok, true) || strpos($hn, 'ip_address') !== false || strpos($hn, 'ipaddress') !== false || strpos($hn, 'ipv4') !== false) {
                $field = 'ip';
            } elseif (strpos($hn, 'created') !== false || strpos($hn, 'signup') !== false || strpos($hn, 'sign_up') !== false || strpos($hn, 'subscrib') !== false || strpos($hn, 'opt_in') !== false || strpos($hn, 'optin') !== false || strpos($hn, 'join') !== false || strpos($hn, 'register') !== false || strpos($hn, 'timestamp') !== false || in_array('date', $tok, true)) {
                $field = 'created_at';
            }
        }
        if ($field !== null && !isset($col[$field])) $col[$field] = $i;
    }
    if (!isset($col['email']) && !isset($col['phone'])) {
        $out['errors'][] = 'No email (or phone) column found. Columns seen: ' . implode(', ', array_map(function ($h) { return trim((string) $h); }, $header));
        fclose($fh);
        return $out;
    }

    $tag = null;
    if (trim((string) $source_tag) !== '' && function_exists('lmeg_get_or_create_tag')) {
        $src = trim((string) $source_tag);
        $tag = lmeg_get_or_create_tag('source:' . sanitize_title($src), 'Source: ' . $src, false);
    }

    $get = function ($row, $field) use ($col, $utrim) {
        return isset($col[$field], $row[$col[$field]]) ? $utrim($row[$col[$field]]) : '';
    };
    $to_mysql = function ($v) {
        $v = trim((string) $v);
        if ($v === '') return null;
        if (ctype_digit($v)) { $ts = (int) $v; if ($ts > 20000000000) $ts = (int) round($ts / 1000); } // sec / ms epoch
        else { $ts = strtotime($v); }
        return $ts ? gmdate('Y-m-d H:i:s', $ts) : null;
    };

    while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        if ($out['total'] >= 200000) { $out['errors'][] = 'Stopped at 200,000 rows (safety cap).'; break; }
        if (count(array_filter($row, function ($c) use ($utrim) { return $utrim($c) !== ''; })) === 0) continue;
        $out['total']++;

        $email = strtolower($get($row, 'email'));
        $phone = preg_replace('/[^0-9+]/', '', $get($row, 'phone'));
        if ($email !== '' && !is_email($email)) { $out['skipped']++; continue; }
        if ($email === '' && $phone === '')       { $out['skipped']++; continue; }

        $ip = $get($row, 'ip');
        if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP)) $ip = '';
        $created = $to_mysql($get($row, 'created_at')) ?: current_time('mysql');
        $unsub   = $to_mysql($get($row, 'unsubscribed_at'));
        $cc      = $get($row, 'country');
        $country = strlen($cc) === 2 ? strtoupper($cc) : null;
        $city    = $get($row, 'city');
        $region  = $get($row, 'region');
        $postal  = $get($row, 'postal_code');

        // Dedupe by email then phone.
        $existing = 0;
        if ($email !== '') $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE email = %s", $email));
        if (!$existing && $phone !== '') $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE phone = %s", $phone));

        if ($existing) {
            $cur = $wpdb->get_row($wpdb->prepare("SELECT ip, created_at FROM $table WHERE id = %d", $existing));
            $upd = [];
            if ($ip !== '' && empty($cur->ip)) $upd['ip'] = substr($ip, 0, 45);
            if ($country) $upd['country'] = $country;
            if ($city !== '')   $upd['city']        = substr($city, 0, 120);
            if ($region !== '') $upd['region']      = substr($region, 0, 120);
            if ($postal !== '') $upd['postal_code'] = substr($postal, 0, 20);
            if ($upd) $wpdb->update($table, $upd, ['id' => $existing]);
            if ($tag) lmeg_attach_tag($existing, $tag->id);
            $out['updated']++;
            continue;
        }

        $wpdb->insert($table, [
            'contact_type'    => ($email === '' && $phone !== '') ? 'phone' : 'email',
            'email'           => $email ?: null,
            'phone'           => $phone ?: null,
            'first_name'      => ($fn = $get($row, 'first_name')) !== '' ? substr($fn, 0, 80) : null,
            'country'         => $country,
            'city'            => $city !== '' ? substr($city, 0, 120) : null,
            'region'          => $region !== '' ? substr($region, 0, 120) : null,
            'postal_code'     => $postal !== '' ? substr($postal, 0, 20) : null,
            'ip'              => $ip !== '' ? substr($ip, 0, 45) : null,
            'email_status'    => 'ok',
            'welcome_sent_at' => $created,   // block any welcome; this is an existing list, not a new opt-in
            'confirmed_at'    => $created,   // treat a migrated list as already confirmed
            'unsubscribed_at' => $unsub,     // preserve prior opt-outs
            'created_at'      => $created,
        ]);
        $id = (int) $wpdb->insert_id;
        if ($id) {
            if ($ip !== '' && $city === '' && !$country) $out['geo_pending']++;
            $rowobj = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
            if ($rowobj && function_exists('lmeg_apply_auto_tags')) lmeg_apply_auto_tags($rowobj);
            if ($tag) lmeg_attach_tag($id, $tag->id);
            $out['imported']++;
        } else {
            $out['skipped']++;
        }
    }
    fclose($fh);
    return $out;
}

function lmeg_set_cookie() {
    $s    = lmeg_get_settings();
    $days = max(1, (int) $s['cookie_days']);
    setcookie(
        LMEG_COOKIE,
        '1',
        time() + $days * DAY_IN_SECONDS,
        COOKIEPATH ?: '/',
        COOKIE_DOMAIN,
        is_ssl(),
        false
    );
}

/* ---------------------------------------------------------------------------
 * Retargeting pixels — Meta / Google / TikTok. Printed high in <head> on the
 * front end so the artist can build ad-retargeting audiences from their site
 * traffic; a conversion event also fires on the signup success page
 * (?lmeg_signup=ok). IDs are sanitized to a safe charset before they touch JS.
 * ------------------------------------------------------------------------- */

add_action('wp_head', 'lmeg_print_pixels', 1);
function lmeg_print_pixels() {
    if (is_admin()) return;
    $s = lmeg_get_settings();
    if (empty($s['pixels_enabled'])) return;

    $clean  = function ($v) { return preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $v); };
    $meta   = $clean($s['pixel_meta']   ?? '');
    $ga     = $clean($s['pixel_ga']     ?? '');
    $tiktok = $clean($s['pixel_tiktok'] ?? '');
    if ($meta === '' && $ga === '' && $tiktok === '') return;

    // A signup just completed → fire a conversion event, not just a pageview.
    $conv = (isset($_GET['lmeg_signup']) && $_GET['lmeg_signup'] === 'ok');

    echo "\n<!-- Fanloop retargeting pixels -->\n";

    if ($meta !== '') {
        echo "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');";
        echo "fbq('init','{$meta}');fbq('track','PageView');" . ($conv ? "fbq('track','Lead');" : '') . "</script>\n";
    }
    if ($ga !== '') {
        echo "<script async src=\"https://www.googletagmanager.com/gtag/js?id={$ga}\"></script>\n";
        echo "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','{$ga}');" . ($conv ? "gtag('event','sign_up');" : '') . "</script>\n";
    }
    if ($tiktok !== '') {
        echo "<script>!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=[\"page\",\"track\",\"identify\",\"instances\",\"debug\",\"on\",\"off\",\"once\",\"ready\",\"alias\",\"group\",\"enableCookie\",\"disableCookie\",\"holdConsent\",\"revokeConsent\",\"grantConsent\"];ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e};ttq.load=function(e,n){var r=\"https://analytics.tiktok.com/i18n/pixel/events.js\";ttq._i=ttq._i||{};ttq._i[e]=[];ttq._i[e]._u=r;ttq._t=ttq._t||{};ttq._t[e]=+new Date;ttq._o=ttq._o||{};ttq._o[e]=n||{};var o=d.createElement(\"script\");o.type=\"text/javascript\";o.async=!0;o.src=r+\"?sdkid=\"+e+\"&lib=\"+t;var a=d.getElementsByTagName(\"script\")[0];a.parentNode.insertBefore(o,a)};ttq.load('{$tiktok}');ttq.page();" . ($conv ? "ttq.track('CompleteRegistration');" : '') . "}(window,document,'ttq');</script>\n";
    }
    echo "<!-- /Fanloop retargeting pixels -->\n";
}

/* ---------------------------------------------------------------------------
 * Assets
 * ------------------------------------------------------------------------- */

add_action('wp_enqueue_scripts', 'lmeg_enqueue');
function lmeg_enqueue() {
    // Load on any page that might render the gate. Cheap; the JS only acts
    // if a .lmeg-form element exists.
    wp_enqueue_style('lmeg-gate', LMEG_PLUGIN_URL . 'assets/gate.css', [], LMEG_VERSION);
    wp_enqueue_script('lmeg-gate', LMEG_PLUGIN_URL . 'assets/gate.js', [], LMEG_VERSION, true);

    // Emit the customisable palette. Two layers:
    //   1) CSS variables scoped to plugin containers (the polite default —
    //      lets an advanced user override via theme CSS if they want).
    //   2) Direct property overrides with !important on the specific
    //      selectors that need them — this is what actually beats a theme's
    //      body/main/main-content rules that would otherwise leak through.
    $s = lmeg_get_settings();
    $primary      = sanitize_hex_color($s['color_primary'])      ?: '#111111';
    $primary_text = sanitize_hex_color($s['color_primary_text']) ?: '#ffffff';
    $accent       = sanitize_hex_color($s['color_accent'])       ?: '#3b82f6';
    $border       = sanitize_hex_color($s['color_border']       ?? '');
    $card_bg      = sanitize_hex_color($s['color_card_bg']      ?? '');
    $card_text    = sanitize_hex_color($s['color_card_text']    ?? '');
    $page_bg      = sanitize_hex_color($s['color_page_bg']      ?? '');
    $placeholder  = sanitize_hex_color($s['color_placeholder']  ?? '');
    $fields_transparent = !empty($s['fields_transparent']);
    $card_transparent   = !empty($s['card_transparent']);

    // Layer 1: CSS variables on every plugin container.
    $vars = ["--lmeg-primary: $primary;", "--lmeg-primary-text: $primary_text;", "--lmeg-accent: $accent;"];
    if ($border)    $vars[] = "--lmeg-border: $border;";
    if ($card_bg)   $vars[] = "--lmeg-card-bg: $card_bg;";
    if ($card_text) $vars[] = "--lmeg-card-text: $card_text;";

    $css  = '.lmeg-form,.lmeg-paywall,.lmeg-embed,.lmeg-upgrade,.lmeg-locked-wrap,.lmeg-gate{' . implode('', $vars) . '}';

    // Layer 1b: SOLID buttons must win over the host theme. Themes routinely
    // style every <button>/submit with their own bg+color at higher
    // specificity, which was turning the artist's Subscribe button into (e.g.)
    // white-on-green regardless of the chosen color. Force the primary color
    // with !important, scoped to solid buttons (outline/ghost variants keep
    // their transparent treatment).
    $solid = ':not(.lmeg-button--outline):not(.lmeg-button--ghost):not(.lmeg-tab)';
    $bsel  = ".lmeg-embed .lmeg-button$solid,.lmeg-form .lmeg-button$solid,.lmeg-paywall .lmeg-button$solid,.lmeg-gate .lmeg-button$solid,.lmeg-upgrade .lmeg-button$solid";
    $css  .= "$bsel{background:$primary !important;color:$primary_text !important;border-color:$primary !important;}";
    $css  .= str_replace('.lmeg-button', '.lmeg-button:hover', $bsel) . "{filter:brightness(.92);background:$primary !important;color:$primary_text !important;}";

    // Layer 1c: form controls (email/phone pill toggle, inputs, selects) must
    // also survive the host theme, which loves to flatten every <button>/input
    // to its own look (Geoffroy's theme was painting both pills identical white
    // with square corners, so you couldn't tell which was selected). We re-
    // assert our design with !important across all plugin containers, using the
    // effective card colors so it works on light AND dark cards. color-mix
    // gives us the translucent track + muted inactive tab from any base color.
    $ctext = $card_text ?: '#1a1a1a';
    $cbg   = $card_bg   ?: '#ffffff';
    $cont  = ['.lmeg-embed', '.lmeg-form', '.lmeg-paywall', '.lmeg-gate', '.lmeg-upgrade'];
    $ex = function ($leaf) use ($cont) {
        return implode(',', array_map(function ($c) use ($leaf) { return "$c $leaf"; }, $cont));
    };
    $css .= $ex('.lmeg-tabs') . '{display:inline-flex !important;align-items:center !important;gap:0 !important;'
          . 'padding:4px !important;margin:0 0 1em !important;width:auto !important;box-sizing:border-box !important;'
          . "background:color-mix(in srgb,$ctext 8%,transparent) !important;border-radius:999px !important;}";
    // margin:0 + inline-flex centering is the key line — themes add a top
    // margin to buttons that pushed the pill off-center inside its track.
    $css .= $ex('.lmeg-tab') . '{appearance:none !important;border:0 !important;background:transparent !important;'
          . "color:color-mix(in srgb,$ctext 58%,transparent) !important;margin:0 !important;"
          . 'display:inline-flex !important;align-items:center !important;justify-content:center !important;'
          . 'padding:.55em 1.2em !important;border-radius:999px !important;box-shadow:none !important;'
          . 'font-weight:600 !important;cursor:pointer !important;line-height:1 !important;'
          . 'width:auto !important;min-height:0 !important;box-sizing:border-box !important;}';
    $css .= $ex('.lmeg-tab.is-active') . "{background:$cbg !important;color:$ctext !important;box-shadow:0 1px 3px rgba(0,0,0,.16) !important;}";
    // Fields — filled by default, or transparent + borderless when chosen.
    // height:auto + min-height:0 + line-height are the fix for themes that pin
    // a fixed height on selects/inputs — with our padding that clipped the text
    // vertically (you only saw the top of the country name). Letting the field
    // grow to its content keeps the whole line visible.
    $fbox = 'height:auto !important;min-height:0 !important;line-height:1.35 !important;margin:0 !important;box-sizing:border-box !important;';
    if ($fields_transparent) {
        $css .= $ex('.lmeg-input') . ',' . $ex('.lmeg-select')
              . "{background:transparent !important;border:0 !important;border-radius:8px !important;"
              . "color:$ctext !important;padding:.6em .2em !important;$fbox}";
    } else {
        $css .= $ex('.lmeg-input') . ',' . $ex('.lmeg-select')
              . "{border-radius:8px !important;border:1px solid color-mix(in srgb,$ctext 22%,transparent) !important;"
              . "background:$cbg !important;color:$ctext !important;padding:.7em .95em !important;$fbox}";
    }
    // Placeholder color — attach the pseudo to EACH selector (appending it to
    // the comma-joined group only styles the LAST one — that was the bug where
    // the placeholder color never reached the embed form).
    $ph  = $placeholder ?: "color-mix(in srgb,$ctext 45%,transparent)";
    $phx = function ($pseudo) use ($cont) {
        return implode(',', array_map(function ($c) use ($pseudo) {
            return "$c .lmeg-input$pseudo,$c .lmeg-select$pseudo";
        }, $cont));
    };
    $css .= $phx('::placeholder') . ',' . $phx('::-webkit-input-placeholder') . "{color:$ph !important;opacity:1 !important;}";

    // Layer 2: Direct !important overrides — only when settings are set.
    if ($card_bg) {
        $css .= '.lmeg-paywall,.lmeg-gate,.lmeg-embed--card{background:' . $card_bg . ' !important;}';
    }
    if ($card_text) {
        $css .= '.lmeg-paywall,.lmeg-paywall *,.lmeg-gate,.lmeg-gate *,.lmeg-embed--card,.lmeg-embed--card *{color:' . $card_text . ' !important;}';
        // Preserve button text color — those buttons use --lmeg-primary-text.
        $css .= '.lmeg-paywall .lmeg-button,.lmeg-gate .lmeg-button,.lmeg-embed--card .lmeg-button{color:' . $primary_text . ' !important;}';
    }
    if ($page_bg) {
        $css .= '.lmeg-locked-wrap{background:' . $page_bg . ' !important;}';
        // Also cover the parent theme wrappers commonly used for the post
        // area, so the color extends edge-to-edge instead of leaving a
        // theme-colored gap around the gate.
        $css .= 'body.lmeg-page-bg{background:' . $page_bg . ' !important;}';
    }

    // Transparent card — no fill, border, or shadow, so the form sits directly
    // on the page. Emitted last so it wins over any card background above.
    if ($card_transparent) {
        $css .= '.lmeg-embed--card,.lmeg-embed{background:transparent !important;border:0 !important;box-shadow:none !important;}';
    }

    wp_add_inline_style('lmeg-gate', $css);
}
