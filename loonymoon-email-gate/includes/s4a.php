<?php
/**
 * Spotify for Artists (S4A) metrics — the streaming data the public Spotify Web
 * API can't see (streams, monthly + active listeners, saves, playlist adds,
 * super listeners, followers, top songs/playlists, listener geography).
 *
 * S4A has no API, so Fanloop can't fetch this itself — it has to be FED, two ways
 * that share one table (lmeg_s4a_snapshots):
 *   1. PASTE  — paste the S4A JSON export into Spotify for Artists → Import.
 *   2. PUSH   — POST the same JSON to ?lmeg_s4a=ingest&token=<secret> (for the
 *               Spotify-tracker pipeline / Porter Brain to push on a schedule).
 * Each import is a dated snapshot, so repeated imports build the trend.
 */

if (!defined('ABSPATH')) {
    exit;
}

// v2: meta TEXT → MEDIUMTEXT (per-song daily series for the top 20 songs is
// ~120KB — TEXT's 64KB cap would truncate the JSON, or fail the insert in strict mode).
if (!defined('LMEG_S4A_DB_VERSION')) define('LMEG_S4A_DB_VERSION', '3');

function lmeg_s4a_table() { global $wpdb; return $wpdb->prefix . 'lmeg_s4a_snapshots'; }

add_action('init', 'lmeg_s4a_maybe_install', 1);
function lmeg_s4a_maybe_install() {
    if (get_option('lmeg_s4a_db_version') === LMEG_S4A_DB_VERSION) return;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    global $wpdb;
    $t = lmeg_s4a_table();
    $charset = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $t (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        artist VARCHAR(120) NOT NULL DEFAULT '',
        captured_date DATE NOT NULL,
        `window` VARCHAR(8) NOT NULL DEFAULT '28d',
        monthly_listeners BIGINT NULL,
        streams BIGINT NULL,
        mal BIGINT NULL,
        new_active BIGINT NULL,
        super_listeners BIGINT NULL,
        saves BIGINT NULL,
        playlist_adds BIGINT NULL,
        followers BIGINT NULL,
        streams_per_listener DECIMAL(6,2) NULL,
        changes TEXT NULL,
        top_songs TEXT NULL,
        top_playlists TEXT NULL,
        top_countries TEXT NULL,
        meta MEDIUMTEXT NULL,
        source VARCHAR(16) NOT NULL DEFAULT 'paste',
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY artist_date_win (artist, captured_date, `window`),
        KEY artist (artist)
    ) $charset;");
    update_option('lmeg_s4a_db_version', LMEG_S4A_DB_VERSION);
}

/** Auth token for the push endpoint — generated once, stored in its own option. */
function lmeg_s4a_token() {
    $t = get_option('lmeg_s4a_token', '');
    if (!$t) { $t = wp_generate_password(32, false); update_option('lmeg_s4a_token', $t, false); }
    return $t;
}

/* ---------------------------------------------------------------------------
 * Parse + store
 * ------------------------------------------------------------------------- */

/**
 * Rich per-country listener breakdown from a pull's locations endpoint. Reads
 * raw.locations.geography (bare 2-letter codes + monthly listeners + active +
 * shares), returns the top 20 sorted by monthly listeners:
 *   [['cc'=>'US','num'=>1234,'act'=>456,'pct'=>0.07], …]
 * Pure so the Insights page can rank + quantify markets, not just name them.
 */
function lmeg_s4a_countries_detail($a) {
    $a   = (array) $a;
    // Accept a pre-digested list, the raw locations endpoint, or its geography.
    $geo = $a['top_countries_detail'] ?? ($a['raw']['locations']['geography'] ?? ($a['raw']['locations'] ?? ($a['locations']['geography'] ?? [])));
    $out = [];
    foreach ((array) $geo as $c) {
        if (!is_array($c)) continue;
        $cc  = strtoupper(trim((string) ($c['cc'] ?? $c['name'] ?? '')));
        $num = (int) ($c['num'] ?? $c['numMonthlyListeners'] ?? 0);
        if ($cc === '' || strlen($cc) !== 2 || $num <= 0) continue;
        $out[] = [
            'cc'  => $cc,
            'num' => $num,
            'act' => (int) ($c['activeListeners'] ?? $c['act'] ?? 0),
            'pct' => isset($c['pctMonthlyListeners']) ? (float) $c['pctMonthlyListeners']
                    : (isset($c['pct']) ? (float) $c['pct'] : null),
        ];
    }
    usort($out, function ($x, $y) { return $y['num'] <=> $x['num']; });
    return array_slice($out, 0, 20);
}

/**
 * Compact DAILY timeseries from a pull's stats endpoint
 * (raw.stats.<metric>.current_period_timeseries → [{x:date,y:count}]). Returns a
 * shared date axis + one int array per metric, so the Insights page can draw a
 * real day-by-day trend from a SINGLE snapshot (the snapshot-to-snapshot charts
 * need ≥2 rows). Small (a few ×~29 ints), no raw blob. [] when absent.
 */
function lmeg_s4a_daily_series($a) {
    $a = (array) $a;
    $stats = $a['raw']['stats'] ?? ($a['stats'] ?? []);
    if (!is_array($stats) || !$stats) return [];
    $pull = function ($metric) use ($stats) {
        $ts = $stats[$metric]['current_period_timeseries'] ?? ($stats[$metric]['timeseries'] ?? null);
        if (!is_array($ts) || !$ts) return null;
        $dates = []; $vals = [];
        foreach ($ts as $pt) {
            if (!is_array($pt) || !isset($pt['x'])) continue;
            $dates[] = (string) $pt['x'];
            $vals[]  = (int) round((float) ($pt['y'] ?? 0));
        }
        return $vals ? ['dates' => $dates, 'vals' => $vals] : null;
    };
    $out = [];
    foreach (['streams', 'listeners', 'followers', 'saves'] as $m) {
        $s = $pull($m);
        if (!$s) continue;
        if (empty($out['dates'])) $out['dates'] = $s['dates'];
        $out[$m] = $s['vals'];
    }
    // The API includes the capture day as an incomplete final point that reads 0
    // across every metric — it would render as a cliff to zero and drag the
    // velocity math down. Trim trailing days that are all-zero (guard ≥1 left).
    $metrics = array_values(array_intersect(['streams', 'listeners', 'followers', 'saves'], array_keys($out)));
    if (!empty($out['dates']) && $metrics) {
        for ($len = count($out['dates']); $len > 1; $len--) {
            $allZero = true;
            foreach ($metrics as $mm) { if ((int) ($out[$mm][$len - 1] ?? 0) !== 0) { $allZero = false; break; } }
            if (!$allZero) break;
            array_pop($out['dates']);
            foreach ($metrics as $mm) array_pop($out[$mm]);
        }
    }
    return $out;
}

/**
 * A LEVEL metric (followers) from the daily series: the last non-zero point,
 * not the sum. The pull summed every metric's 28-day timeseries — right for
 * flows (streams, saves) but for followers that produced 28 × the real count
 * (LOONY read 1,800,280 for ~64K). The trailing capture-day 0 is skipped.
 * Falls back to $fallback when the series is absent.
 */
function lmeg_s4a_level($a, $metric, $fallback = null) {
    $a = (array) $a;
    $ts = $a['raw']['stats'][$metric]['current_period_timeseries'] ?? ($a['stats'][$metric]['current_period_timeseries'] ?? null);
    if (is_array($ts) && $ts) {
        for ($i = count($ts) - 1; $i >= 0; $i--) {
            $v = (int) round((float) ($ts[$i]['y'] ?? 0));
            if ($v > 0) return $v;
        }
    }
    return ($fallback === null || $fallback === '') ? null : (int) round((float) $fallback);
}

/**
 * Per-song DAY-BY-DAY series (the pull's song_daily: top ~20 songs × up to 365
 * days of {title,uri,from,to,streams[],listeners[],saves[]}). Stored compact as
 * {t,u,d0,s,li,sv} — dates are implied from d0, one per index — with the same
 * trailing all-zero-day trim as lmeg_s4a_daily_series (S4A includes the capture
 * day as an incomplete 0). li/sv are null unless they align with s. [] when the
 * pull didn't send it (older bookmarklet / pasted exports).
 */
function lmeg_s4a_song_daily($a) {
    $a = (array) $a;
    $list = $a['song_daily'] ?? [];
    if (!is_array($list) || !$list) return [];
    $out = [];
    foreach ($list as $e) {
        if (!is_array($e) || empty($e['from']) || empty($e['streams']) || !is_array($e['streams'])) continue;
        $s  = array_map('intval', array_values($e['streams']));
        $li = is_array($e['listeners'] ?? null) ? array_map('intval', array_values($e['listeners'])) : [];
        $sv = is_array($e['saves'] ?? null) ? array_map('intval', array_values($e['saves'])) : [];
        for ($len = count($s); $len > 1; $len--) {
            if ($s[$len - 1] !== 0 || (int) ($li[$len - 1] ?? 0) !== 0 || (int) ($sv[$len - 1] ?? 0) !== 0) break;
            array_pop($s);
            if (count($li) >= $len) array_pop($li);
            if (count($sv) >= $len) array_pop($sv);
        }
        $out[] = [
            't'  => sanitize_text_field((string) ($e['title'] ?? '')),
            'u'  => (string) ($e['uri'] ?? ''),
            'd0' => substr((string) $e['from'], 0, 10),
            's'  => $s,
            'li' => count($li) === count($s) ? $li : null,
            'sv' => count($sv) === count($s) ? $sv : null,
        ];
    }
    return $out;
}

/**
 * Normalize an S4A payload (single-artist object, OR the {artists:[…]} wrapper
 * my export produces) into one or more snapshot rows. Tolerant of missing keys.
 *
 * @return array list of normalized rows
 */
function lmeg_s4a_parse($data) {
    if (is_string($data)) $data = json_decode($data, true);
    if (!is_array($data)) return [];
    $default_date = !empty($data['captured_at']) ? substr((string) $data['captured_at'], 0, 10) : current_time('Y-m-d');
    $default_win  = 'season';
    if (!empty($data['period']) && stripos((string) $data['period'], '7 day') !== false) $default_win = '7d';
    elseif (!empty($data['period']) && stripos((string) $data['period'], '28 day') !== false) $default_win = '28d';
    elseif (!empty($data['period']) && stripos((string) $data['period'], '12 month') !== false) $default_win = '12mo';
    else $default_win = '28d';

    $artists = isset($data['artists']) && is_array($data['artists']) ? $data['artists'] : [$data];
    $rows = [];
    foreach ($artists as $a) {
        if (!is_array($a)) continue;
        $ss = (array) ($a['streaming_stats_28d'] ?? $a['streaming_stats'] ?? []);
        $ad = (array) ($a['audience_development_28d'] ?? $a['audience_development'] ?? []);
        $num = function ($v) { return ($v === null || $v === '') ? null : (int) round((float) $v); };
        $rows[] = [
            'artist'               => sanitize_text_field((string) ($a['name'] ?? lmeg_artist())),
            'captured_date'        => $default_date,
            'window'               => $default_win,
            'monthly_listeners'    => $num($ss['monthly_listeners'] ?? null),
            'streams'              => $num($ss['streams'] ?? null),
            'mal'                  => $num($ad['monthly_active_listeners'] ?? $ss['monthly_active_listeners'] ?? null),
            'new_active'           => $num($ad['new_active_listeners'] ?? null),
            'super_listeners'      => $num($ad['super_listeners'] ?? null),
            'saves'                => $num($ss['saves'] ?? null),
            'playlist_adds'        => $num($ss['playlist_adds'] ?? null),
            'followers'            => lmeg_s4a_level($a, 'followers', $ss['followers'] ?? null),
            'streams_per_listener' => isset($ss['streams_per_listener']) ? (float) $ss['streams_per_listener'] : null,
            'changes'              => wp_json_encode([
                'monthly_listeners' => $ss['monthly_listeners_change_pct'] ?? null,
                'streams'           => $ss['streams_change_pct'] ?? null,
                'mal'               => $ad['monthly_active_listeners_change_pct'] ?? null,
                'new_active'        => $ad['new_active_listeners_change_pct'] ?? null,
                'super_listeners'   => $ad['super_listeners_change_pct'] ?? null,
                'saves'             => $ss['saves_change_pct'] ?? null,
                'playlist_adds'     => $ss['playlist_adds_change_pct'] ?? null,
                'followers'         => $ss['followers_change_pct'] ?? null,
            ]),
            'top_songs'            => wp_json_encode(array_values((array) ($a['songs'] ?? $a['top_songs_last_7d'] ?? $a['top_songs'] ?? []))),
            'top_playlists'        => wp_json_encode(array_values((array) ($a['top_playlists_last_7d'] ?? $a['top_playlists'] ?? []))),
            'top_countries'        => wp_json_encode(array_values((array) ($ad['top_active_listener_countries'] ?? $a['top_countries'] ?? []))),
            'meta'                 => wp_json_encode([
                'recent_release'      => $a['recent_release'] ?? null,
                'listening_now'       => $a['listening_now'] ?? null,
                'pct_streams_from_mal'=> $ad['pct_streams_from_mal'] ?? null,
                'spotify_artist_id'   => $a['spotify_artist_id'] ?? null,
                // Listener demographics + city geography the pull fetches — kept in
                // meta so the Insights page can show WHO and WHERE (no schema change).
                'gender'              => $a['gender'] ?? null,
                'gender_by_age'       => $a['gender_by_age'] ?? null,
                'top_cities'          => array_values((array) ($a['top_cities'] ?? [])),
                // Rich per-country listener breakdown from the locations endpoint
                // (code + monthly listeners + active + share) — the flat
                // top_countries column keeps only names, so the Insights page can
                // rank and quantify markets from meta without a schema change.
                'countries'           => lmeg_s4a_countries_detail($a),
                // Daily 28-day timeseries (streams/listeners/followers/saves) so
                // the Insights page can draw a real day-by-day trend from a single
                // snapshot — richer than the sparse snapshot-to-snapshot charts.
                'daily'               => lmeg_s4a_daily_series($a),
                // Per-song day-by-day streams/listeners/saves (top 20 songs, up
                // to 365 days) — powers the song overlay's true 7/28/custom ranges.
                'song_daily'          => lmeg_s4a_song_daily($a),
                // 7-day per-song streams — lets the Insights page compute momentum
                // (recent 7d pace vs the 28d run-rate) from a single snapshot.
                'songs_7d'            => array_values((array) ($a['top_songs_last_7d'] ?? [])),
                // Per-release 28d streams — a COMPACT summary only (the full
                // raw.releases with recordingStats is ~50KB and would blow the
                // TEXT meta column; name/streams/type/date/uri is ~2KB).
                'releases'            => array_map(function ($r) {
                    return [
                        'name'    => (string) ($r['albumName'] ?? ''),
                        'streams' => (int) ($r['numStreams'] ?? 0),
                        'type'    => (string) ($r['releaseType'] ?? ''),
                        'date'    => (string) ($r['releaseDate'] ?? ''),
                        'uri'     => (string) ($r['albumUri'] ?? ''),
                    ];
                }, array_values((array) ($a['releases'] ?? ($a['raw']['releases']['releases'] ?? [])))),
            ]),
        ];
    }
    return $rows;
}

/** Upsert a snapshot row (unique on artist+date+window). Returns rows written. */
function lmeg_s4a_store($rows, $source = 'paste') {
    global $wpdb;
    $rows = (array) $rows;
    $mine = function_exists('lmeg_artist') ? (string) lmeg_artist() : '';
    // Multi-tenant isolation: each Fanloop site stores ONLY its own artist. A
    // multi-artist import (e.g. a whole-roster push) is filtered down to this
    // site's artist; a single-artist import is always accepted as-is.
    if (count($rows) > 1 && $mine !== '') {
        $rows = array_values(array_filter($rows, function ($r) use ($mine) {
            return isset($r['artist']) && strcasecmp((string) $r['artist'], $mine) === 0;
        }));
    }
    // A single-artist import under a foreign NAME but THIS site's Spotify id is
    // the scraper mislabelling the artist (S4A's nav links share the artist URL
    // and "Video & Visuals Beta" arrived as the name on 2026-09-08). Snapshots
    // are keyed by name, so a wrong name strands the day's data — rename it.
    if ($mine !== '' && count($rows) === 1 && isset($rows[0]['artist']) && strcasecmp((string) $rows[0]['artist'], $mine) !== 0) {
        $in_id = lmeg_s4a_row_spotify_id($rows[0]);
        if ($in_id !== '' && $in_id === lmeg_s4a_known_spotify_id($mine)) $rows[0]['artist'] = $mine;
    }
    $t = lmeg_s4a_table();
    $n = 0;
    foreach ($rows as $r) {
        if (empty($r['captured_date']) || empty($r['artist'])) continue;
        $r['source']     = in_array($source, ['paste', 'push'], true) ? $source : 'paste';
        $r['created_at'] = current_time('mysql');
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $t WHERE artist = %s AND captured_date = %s AND `window` = %s",
            $r['artist'], $r['captured_date'], $r['window']
        ));
        if ($exists) { $wpdb->update($t, $r, ['id' => (int) $exists]); }
        else { $wpdb->insert($t, $r); }
        $n++;
        // Self-heal: a same-day row stored under another name but carrying this
        // artist's Spotify id is a mislabelled duplicate (see above) — drop it so
        // it can't linger as a phantom artist in the switcher.
        $sid = lmeg_s4a_row_spotify_id($r);
        if ($sid !== '' && $mine !== '' && strcasecmp((string) $r['artist'], $mine) === 0) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM $t WHERE artist <> %s AND captured_date = %s AND `window` = %s AND meta LIKE %s",
                $r['artist'], $r['captured_date'], $r['window'], '%' . $wpdb->esc_like('"spotify_artist_id":"' . $sid . '"') . '%'
            ));
        }
    }
    return $n;
}

/** The Spotify artist id a parsed snapshot row carries in its meta ('' when none). */
function lmeg_s4a_row_spotify_id($r) {
    $m = isset($r['meta']) ? (is_array($r['meta']) ? $r['meta'] : json_decode((string) $r['meta'], true)) : null;
    return (is_array($m) && !empty($m['spotify_artist_id'])) ? (string) $m['spotify_artist_id'] : '';
}

/** The Spotify artist id this site's artist is already known by (latest snapshot carrying one); '' when none yet. */
function lmeg_s4a_known_spotify_id($artist) {
    global $wpdb;
    if (empty($wpdb)) return '';
    $t = lmeg_s4a_table();
    $meta = $wpdb->get_var($wpdb->prepare(
        "SELECT meta FROM $t WHERE artist = %s AND meta LIKE %s ORDER BY captured_date DESC, id DESC LIMIT 1",
        $artist, '%' . $wpdb->esc_like('"spotify_artist_id":"') . '%'
    ));
    return lmeg_s4a_row_spotify_id(['meta' => $meta]);
}

/* ---------------------------------------------------------------------------
 * Demo data — a synthetic pull in EXACTLY the shape the daily pipeline sends
 * (songs, 7d songs, daily stats, per-song daily, gender, age, cities,
 * countries, playlists, releases, headlines), so Spotify Insights can render
 * every section on a fresh site via ?demo=1. Never written to the DB.
 * Deterministic (tiny LCG) so the demo looks the same on every load.
 * ------------------------------------------------------------------------- */
function lmeg_s4a_demo_payload($artist, $offset_days = 0) {
    $seed = 20260906;
    $rnd = function ($lo, $hi) use (&$seed) { $seed = ($seed * 1103515245 + 12345) % 2147483648; return $lo + ($seed / 2147483648) * ($hi - $lo); };
    $today = strtotime(current_time('Y-m-d')) - $offset_days * 86400;
    $d = function ($ago) use ($today) { return date('Y-m-d', $today - $ago * 86400); };
    $scale = $offset_days ? 0.985 : 1.0;   // yesterday ran a touch lower → real deltas
    // Songs: 28d streams (desc), listeners, saves; one high-save fan favourite
    // (Glasshouse) and one breakout in the last 7 days (Neon Rain).
    $titles = ['Midnight Traffic', 'Paper Planets', 'Glasshouse', 'Slow Motion Sunday', 'Neon Rain', 'Tidewater', 'Static Bloom', 'Northbound',
               'Honey & Gasoline', 'Afterglow (Live)', 'Cold Coffee', 'Satellite Heart', 'Wildfire Season', 'Blue Hour'];
    $pace7 = ['Neon Rain' => 1.62, 'Tidewater' => 1.18, 'Blue Hour' => 1.35, 'Midnight Traffic' => 0.97, 'Paper Planets' => 0.74, 'Afterglow (Live)' => 0.62];
    $songs = []; $songs7 = []; $s28 = 48200;
    foreach ($titles as $i => $t) {
        $st = (int) round($s28 * $scale);
        $saveRate = $t === 'Glasshouse' ? 0.061 : ($t === 'Afterglow (Live)' ? 0.012 : $rnd(0.022, 0.036));
        $songs[]  = ['title' => $t, 'streams' => $st, 'listeners' => (int) round($st / $rnd(1.5, 1.9)), 'saves' => (int) round($st * $saveRate), 'uri' => ''];
        $songs7[] = ['title' => $t, 'streams' => (int) round($st / 4 * ($pace7[$t] ?? $rnd(0.9, 1.06)))];
        $s28 = (int) round($s28 * $rnd(0.72, 0.9));
    }
    // Daily 28-day artist series (weekly wave + noise) with the capture day as
    // the trailing incomplete 0, exactly like S4A.
    // Flows get a bump on the demo send days (lmeg_si_demo_marks: 9 and 23 days
    // ago) so the "campaign lift" readouts tell a coherent story.
    $bump = [8 => 1.28, 7 => 1.22, 6 => 1.12, 22 => 1.26, 21 => 1.2, 20 => 1.12];
    $ts = function ($base, $amp, $growth = 0, $level = false) use ($rnd, $d, $scale, $bump) {
        $out = [];
        for ($i = 27; $i >= 0; $i--) {
            $wave = 1 + $amp * sin(($i % 7) / 7 * 2 * M_PI);
            $v = $level ? $base + $growth * (27 - $i) : $base * $wave * $rnd(0.9, 1.1) * (1 + $growth * (27 - $i)) * ($bump[$i] ?? 1);
            $out[] = ['x' => $d($i + 1), 'y' => (string) (int) round($level ? $v : $v * $scale)];   // levels aren't scaled
        }
        $out[] = ['x' => $d(0), 'y' => '0'];
        return $out;
    };
    $streamsTs = $ts(5280, 0.14, 0.004); $listenersTs = $ts(3300, 0.12, 0.003); $savesTs = $ts(108, 0.1, 0.006);
    $followersTs = $ts(8240 - 27 * 6 - ($offset_days ? 6 : 0), 0, 6, true);
    $sum = function ($t) { $s = 0; foreach ($t as $p) $s += (int) $p['y']; return $s; };
    $stat = function ($t) use ($sum) { return ['current_period_timeseries' => $t, 'current_period_agg' => (string) $sum($t), 'previous_period_agg' => (string) (int) round($sum($t) / 1.04), 'period_change' => '', 'period_change_pct' => 4.1]; };
    $streams28 = $sum($streamsTs);
    // Per-song daily (top 8, 120 days): Neon Rain ramps over the last 10 days.
    $songDaily = [];
    // Top 8 by streams + "Blue Hour" (the single released 19 days ago in the
    // demo overview) so the launch comparison has two matched singles.
    $dailySongs = array_slice($songs, 0, 8);
    foreach ($songs as $s) { if ($s['title'] === 'Blue Hour') $dailySongs[] = $s; }
    foreach ($dailySongs as $s) {
        $perDay = $s['streams'] / 28; $arr = []; $li = []; $sv = [];
        for ($i = 119; $i >= 0; $i--) {
            $v = $perDay * (1 + 0.12 * sin(($i % 7) / 7 * 2 * M_PI)) * $rnd(0.88, 1.12);
            if ($s['title'] === 'Neon Rain' && $i < 10) $v *= 1 + (10 - $i) * 0.09;
            if ($s['title'] === 'Paper Planets') $v *= 1 + ($i - 60) * 0.002;
            if ($s['title'] === 'Blue Hour') $v = ($i > 19) ? 0 : $perDay * (1.6 + 4.2 * exp(-(19 - $i) / 5));   // didn't exist before release day; launch spike then decay
            $arr[] = (int) round($v); $li[] = (int) round($v / 1.7); $sv[] = (int) round($v * 0.03);
        }
        $songDaily[] = ['title' => $s['title'], 'uri' => '', 'from' => $d(119), 'to' => $d(0), 'streams' => $arr, 'listeners' => $li, 'saves' => $sv];
    }
    $ml = (int) round(61400 * $scale); $mal = (int) round(24600 * $scale);
    $geo = [['US', 27100, .44], ['CA', 12900, .21], ['GB', 6100, .10], ['DE', 3300, .054], ['AU', 2800, .046], ['FR', 1900, .031], ['NL', 1300, .021], ['SE', 1100, .018], ['BR', 900, .015], ['MX', 800, .013]];
    $geography = array_map(function ($g) use ($ml) { return ['name' => $g[0], 'num' => (string) $g[1], 'activeListeners' => (string) (int) round($g[1] * 0.4), 'pctActiveListeners' => 0.4, 'pctMonthlyListeners' => $g[1] / max(1, $ml)]; }, $geo);
    $cities = [['Toronto', 4120, 'ON', 'CA'], ['Los Angeles', 3880, 'CA', 'US'], ['New York', 3410, 'NY', 'US'], ['London', 2950, '', 'GB'], ['Montreal', 2300, 'QC', 'CA'], ['Chicago', 1900, 'IL', 'US'], ['Sydney', 1450, 'NSW', 'AU'], ['Berlin', 1210, '', 'DE']];
    $ageRow = function ($f, $m) { return ['female' => (string) $f, 'male' => (string) $m, 'nonbinary' => (string) (int) round(($f + $m) * 0.014), 'unknown' => (string) (int) round(($f + $m) * 0.03)]; };
    return [
        'name' => $artist, 'spotify_artist_id' => 'demo',
        'streaming_stats_28d' => ['monthly_listeners' => $ml, 'streams' => $streams28, 'streams_per_listener' => 2.41, 'saves' => $sum($savesTs), 'playlist_adds' => (int) round(5900 * $scale), 'followers' => 8240],
        'audience_development_28d' => ['monthly_active_listeners' => $mal, 'pct_streams_from_mal' => 58, 'top_active_listener_countries' => ['United States', 'Canada', 'United Kingdom']],
        'top_songs_last_7d' => array_slice($songs7, 0, 10),
        'songs' => $songs,
        'top_cities' => array_map(function ($c) { return ['name' => $c[0], 'num' => (string) $c[1], 'region' => $c[2], 'country' => $c[3]]; }, $cities),
        'gender' => ['female' => '34100', 'male' => '24600', 'nonbinary' => '900', 'unknown' => '1800'],
        'gender_by_age' => ['age_0_17_gender' => $ageRow(410, 260), 'age_18_24_gender' => $ageRow(9800, 6100), 'age_25_34_gender' => $ageRow(15200, 11900), 'age_35_44_gender' => $ageRow(5900, 4300), 'age_45_59_gender' => $ageRow(2100, 1600), 'age_60_150_gender' => $ageRow(690, 440)],
        // "Fresh Finds" only lands TODAY so the demo shows an editorial pickup.
        'top_playlists' => array_values(array_filter([
            ['title' => 'Radio', 'author' => 'Spotify', 'streams' => 9800, 'listeners' => 5100, 'followers' => null, 'numTracks' => 10, 'uri' => 'spotify:user:spotify:playlist:radio', 'type' => 'personalized'],
            ['title' => 'Discover Weekly', 'author' => 'Spotify', 'streams' => 6200, 'listeners' => 4900, 'followers' => null, 'numTracks' => 30, 'uri' => 'spotify:playlist:demo-dw', 'type' => 'personalized'],
            ['title' => 'Indie Pop Chill', 'author' => 'Spotify', 'streams' => 4100, 'listeners' => 3300, 'followers' => 812000, 'numTracks' => 120, 'uri' => 'spotify:playlist:demo-ipc', 'type' => 'curated'],
            $offset_days ? null : ['title' => 'Fresh Finds', 'author' => 'Spotify', 'streams' => 2900, 'listeners' => 2500, 'followers' => 1400000, 'numTracks' => 100, 'uri' => 'spotify:playlist:demo-ff', 'type' => 'curated'],
            ['title' => 'late night drive', 'author' => 'maya.k', 'streams' => 1700, 'listeners' => 900, 'followers' => 4300, 'numTracks' => 64, 'uri' => 'spotify:playlist:demo-lnd', 'type' => 'listener'],
            ['title' => 'Release Radar', 'author' => 'Spotify', 'streams' => 1400, 'listeners' => 1300, 'followers' => null, 'numTracks' => 30, 'uri' => 'spotify:playlist:demo-rr', 'type' => 'personalized'],
        ])),
        'song_daily' => $songDaily,
        'raw' => [
            'stats' => ['streams' => $stat($streamsTs), 'listeners' => $stat($listenersTs), 'followers' => $stat($followersTs), 'saves' => $stat($savesTs)],
            'headlines' => ['headlines' => ['activeStreamsPct' => 0.58, 'streamsPerListener' => 2.41, 'locations' => ['countries' => [['name' => 'United States', 'rank' => '1'], ['name' => 'Canada', 'rank' => '2'], ['name' => 'United Kingdom', 'rank' => '3']]], 'monthlyActiveListeners' => (string) $mal, 'monthlyListeners' => (string) $ml]],
            'locations' => ['geography' => $geography],
            'releases'  => ['releases' => [
                ['albumName' => 'Glasshouse EP', 'albumUri' => 'spotify:album:demo-glasshouse', 'releaseType' => '', 'releaseDate' => '', 'numStreams' => (string) (int) round(88400 * $scale)],
                ['albumName' => 'Blue Hour', 'albumUri' => 'spotify:album:demo-bluehour', 'releaseType' => '', 'releaseDate' => '', 'numStreams' => (string) (int) round(61200 * $scale)],
                ['albumName' => 'Midnight Traffic', 'albumUri' => 'spotify:album:demo-midnight', 'releaseType' => '', 'releaseDate' => '', 'numStreams' => (string) (int) round(52300 * $scale)],
                ['albumName' => 'Paper Planets', 'albumUri' => 'spotify:album:demo-paper', 'releaseType' => '', 'releaseDate' => '', 'numStreams' => (string) (int) round(31000 * $scale)],
            ]],
            'songs365' => null,
        ],
    ];
}

/** Two parsed demo snapshot rows (yesterday, today) — arrays, never stored. */
function lmeg_s4a_demo_rows($artist = null) {
    $artist = $artist ?: lmeg_artist();
    $rows = [];
    foreach ([1, 0] as $off) {
        $date = date('Y-m-d', strtotime(current_time('Y-m-d')) - $off * 86400);
        $parsed = lmeg_s4a_parse(['captured_at' => $date . 'T09:00:00Z', 'period' => 'Last 28 days', 'artists' => [lmeg_s4a_demo_payload($artist, $off)]]);
        if (!$parsed) continue;
        $r = $parsed[0]; $r['id'] = 0; $r['source'] = 'demo'; $r['created_at'] = $date . ' 09:00:00';
        $rows[] = $r;
    }
    return $rows;
}

/** The most recent snapshot for an artist (defaults to this site's artist). */
function lmeg_s4a_latest($artist = null, $window = '28d') {
    global $wpdb;
    $artist = $artist ?: lmeg_artist();
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM " . lmeg_s4a_table() . " WHERE artist = %s AND `window` = %s ORDER BY captured_date DESC LIMIT 1",
        $artist, $window
    ));
}

/**
 * The snapshot on or before a date (same artist+window) — slim: just the
 * columns the market-movement comparison needs (countries via JSON_EXTRACT,
 * full-meta fallback). null when nothing that old exists.
 */
function lmeg_s4a_at($artist, $window, $on_or_before) {
    global $wpdb;
    $artist = $artist ?: lmeg_artist();
    $t = lmeg_s4a_table();
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT captured_date, monthly_listeners, JSON_EXTRACT(meta, '$.countries') AS countries FROM $t
         WHERE artist = %s AND `window` = %s AND captured_date <= %s ORDER BY captured_date DESC LIMIT 1",
        $artist, $window, $on_or_before
    ));
    if ($wpdb->last_error) {
        $wpdb->last_error = '';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT captured_date, monthly_listeners, meta FROM $t
             WHERE artist = %s AND `window` = %s AND captured_date <= %s ORDER BY captured_date DESC LIMIT 1",
            $artist, $window, $on_or_before
        ));
        if ($row && isset($row->meta)) { $m = json_decode((string) $row->meta, true); $row->countries = wp_json_encode($m['countries'] ?? []); unset($row->meta); }
    }
    return $row ?: null;
}

/** The snapshot immediately before $before_date (same artist+window), or null. */
function lmeg_s4a_prev($artist, $window, $before_date) {
    global $wpdb;
    $artist = $artist ?: lmeg_artist();
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM " . lmeg_s4a_table() . " WHERE artist = %s AND `window` = %s AND captured_date < %s ORDER BY captured_date DESC LIMIT 1",
        $artist, $window, $before_date
    ));
}

/** A metric's value series over time (oldest→newest) for the trend chart. */
function lmeg_s4a_series($metric, $artist = null, $window = '28d', $limit = 60) {
    global $wpdb;
    $allowed = ['monthly_listeners', 'streams', 'mal', 'saves', 'playlist_adds', 'followers', 'super_listeners', 'new_active'];
    if (!in_array($metric, $allowed, true)) return [];
    $artist = $artist ?: lmeg_artist();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT captured_date, `$metric` v FROM " . lmeg_s4a_table() . "
         WHERE artist = %s AND `window` = %s AND `$metric` IS NOT NULL
         ORDER BY captured_date ASC LIMIT %d", $artist, $window, (int) $limit
    ));
    return $rows;
}

/** Every snapshot row for an artist+window, oldest→newest — powers per-song
 *  history (each row's top_songs + meta.songs_7d is one point per capture). */
function lmeg_s4a_history($artist = null, $window = '28d', $limit = 120) {
    global $wpdb;
    $artist = $artist ?: lmeg_artist();
    $t = lmeg_s4a_table();
    // meta is ~110KB per row since song_daily (v3.194); per-song history only
    // needs meta.songs_7d, so pull just that with JSON_EXTRACT (MySQL 5.7+ /
    // MariaDB 10.2+) — 120 rows × 110KB of JSON decoding otherwise, growing
    // by a row a day. Falls back to the full column where JSON functions
    // aren't available.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT captured_date, top_songs, JSON_EXTRACT(meta, '$.songs_7d') AS songs_7d FROM $t
         WHERE artist = %s AND `window` = %s
         ORDER BY captured_date ASC LIMIT %d", $artist, $window, (int) $limit
    ));
    if ($wpdb->last_error) {
        $wpdb->last_error = '';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT captured_date, top_songs, meta FROM $t
             WHERE artist = %s AND `window` = %s
             ORDER BY captured_date ASC LIMIT %d", $artist, $window, (int) $limit
        ));
    }
    return $rows;
}

/** Distinct artists we have snapshots for (for the switcher). */
function lmeg_s4a_artists() {
    global $wpdb;
    return $wpdb->get_col("SELECT DISTINCT artist FROM " . lmeg_s4a_table() . " ORDER BY artist ASC");
}

/* ---------------------------------------------------------------------------
 * Push endpoint — POST JSON to ?lmeg_s4a=ingest&token=<secret>
 * ------------------------------------------------------------------------- */
add_action('init', 'lmeg_s4a_router');
function lmeg_s4a_router() {
    if (($_GET['lmeg_s4a'] ?? '') !== 'ingest') return;
    $given = isset($_GET['token']) ? (string) wp_unslash($_GET['token']) : '';
    if (!hash_equals(lmeg_s4a_token(), $given)) { status_header(401); exit; }
    $raw  = file_get_contents('php://input');
    $rows = lmeg_s4a_parse($raw);
    if (!$rows) { status_header(400); header('Content-Type: application/json'); echo '{"ok":false,"error":"no parseable data"}'; exit; }
    $n = lmeg_s4a_store($rows, 'push');
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    echo wp_json_encode(['ok' => true, 'stored' => $n]);
    lmeg_s4a_after_ingest();
    exit;
}

/**
 * Write today's stage reading and send the daily brief as soon as the pull lands,
 * instead of waiting for the minute tick. On some hosts WP-Cron never runs
 * (tauromusic.com on Nestify: nothing ran from 2026-08-29 on), so the brief never
 * went out. The response is flushed first so the pusher isn't kept waiting;
 * lmeg_brief_claim_day() stops a concurrent cron tick from sending it twice.
 */
function lmeg_s4a_after_ingest() {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    else flush();
    if (function_exists('lmeg_si_stage_log_tick')) lmeg_si_stage_log_tick();
    if (function_exists('lmeg_daily_brief_tick')) lmeg_daily_brief_tick();
}

/* ---------------------------------------------------------------------------
 * Admin page
 * ------------------------------------------------------------------------- */
add_action('admin_menu', function () {
    add_submenu_page('lmeg', 'Spotify for Artists', 'Spotify for Artists', 'manage_options', 'lmeg-s4a', 'lmeg_admin_s4a');
}, 21);

function lmeg_admin_s4a() {
    if (!current_user_can('manage_options')) return;
    $notice = '';

    // Paste import.
    if (isset($_POST['lmeg_s4a_nonce']) && wp_verify_nonce($_POST['lmeg_s4a_nonce'], 'lmeg_s4a')) {
        $raw  = (string) wp_unslash($_POST['s4a_json'] ?? '');
        $rows = lmeg_s4a_parse($raw);
        if ($rows) {
            $n = lmeg_s4a_store($rows, 'paste');
            $names = implode(', ', array_map(function ($r) { return $r['artist']; }, $rows));
            $notice = '<div class="notice notice-success is-dismissible"><p>Imported <strong>' . (int) $n . '</strong> snapshot(s): ' . esc_html($names) . '.</p></div>';
        } else {
            $notice = '<div class="notice notice-error"><p>Couldn\'t parse that — paste the S4A JSON export (an object with <code>streaming_stats_28d</code>, or an <code>artists</code> array).</p></div>';
        }
    }

    // Per-site isolation: show only this site's own artist (no cross-artist switcher).
    $sel     = lmeg_artist();
    $artists = [$sel];
    $snap    = lmeg_s4a_latest($sel);
    $changes = $snap && $snap->changes ? (array) json_decode($snap->changes, true) : [];
    $card    = 'background:linear-gradient(160deg,#161826,#1C1F2E);border:1px solid rgba(255,255,255,.08);border-radius:14px;padding:14px 16px;color:#F4F5F7;';
    $lbl     = 'font:600 11px/1 var(--lmegA-font,inherit);letter-spacing:.06em;text-transform:uppercase;color:#8B90A0;';
    $ingest_url = home_url('/?lmeg_s4a=ingest&token=' . lmeg_s4a_token());

    $chip = function ($pct) {
        if ($pct === null || $pct === '') return '';
        $pct = (float) $pct; $c = $pct > 0 ? '#34D399' : ($pct < 0 ? '#F87171' : '#8B90A0');
        return '<span style="font-size:12px;font-weight:600;color:' . $c . ';margin-left:6px;">' . ($pct > 0 ? '+' : '') . rtrim(rtrim(number_format($pct, 1), '0'), '.') . '%</span>';
    };
    $kpi = function ($label, $val, $pct) use ($card, $lbl, $chip) {
        $v = ($val === null) ? '—' : number_format_i18n((int) $val);
        return '<div style="' . $card . '"><div style="font:800 26px/1 var(--lmegA-font,inherit);font-variant-numeric:tabular-nums;">' . esc_html($v) . $chip($pct) . '</div><div style="' . $lbl . 'margin-top:6px;">' . esc_html($label) . '</div></div>';
    };
    ?>
    <div class="wrap lmeg-admin">
        <h1>Fanloop — Spotify for Artists</h1>
        <?php echo $notice; ?>
        <p style="max-width:820px;">The streaming numbers the public Spotify API can't see — <strong>streams, listeners, saves, playlist adds, super listeners, followers</strong> — pulled from your Spotify&nbsp;for&nbsp;Artists dashboard. Import a snapshot below; each import builds the trend.</p>

        <?php if (count($artists) > 1) : ?>
        <p style="margin:10px 0;">
            <?php foreach ($artists as $a) : ?>
                <a href="<?php echo esc_url(add_query_arg('artist', rawurlencode($a))); ?>" class="button<?php echo $a === $sel ? ' button-primary' : ''; ?>" style="margin-right:4px;"><?php echo esc_html($a); ?></a>
            <?php endforeach; ?>
        </p>
        <?php endif; ?>

        <?php if ($snap) : ?>
            <p style="color:#8B90A0;margin:6px 0 12px;"><strong style="color:#F4F5F7;"><?php echo esc_html($snap->artist); ?></strong> · last <?php echo esc_html($snap->window); ?> · captured <?php echo esc_html($snap->captured_date); ?></p>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;max-width:1040px;margin-bottom:14px;">
                <?php
                echo $kpi('Monthly listeners', $snap->monthly_listeners, $changes['monthly_listeners'] ?? null);
                echo $kpi('Streams', $snap->streams, $changes['streams'] ?? null);
                echo $kpi('Active listeners', $snap->mal, $changes['mal'] ?? null);
                echo $kpi('New active', $snap->new_active, $changes['new_active'] ?? null);
                echo $kpi('Super listeners', $snap->super_listeners, $changes['super_listeners'] ?? null);
                echo $kpi('Saves', $snap->saves, $changes['saves'] ?? null);
                echo $kpi('Playlist adds', $snap->playlist_adds, $changes['playlist_adds'] ?? null);
                echo $kpi('Followers', $snap->followers, $changes['followers'] ?? null);
                ?>
            </div>

            <?php
            $ser = lmeg_s4a_series('streams', $sel, $snap->window);
            if (count($ser) >= 2 && function_exists('lmeg_chart_line')) : ?>
            <div style="<?php echo $card; ?>max-width:1040px;margin-bottom:14px;">
                <div style="<?php echo $lbl; ?>margin-bottom:6px;">Streams over time</div>
                <?php echo lmeg_chart_line(array_map(function ($r) { return (int) $r->v; }, $ser), [
                    'color' => '#1DB954', 'uid' => 's4a-streams', 'h' => 66,
                    'labels' => array_map(function ($r) { return date_i18n('M j', strtotime($r->captured_date)); }, $ser),
                    'suffix' => ' streams',
                ]); ?>
            </div>
            <?php elseif (function_exists('lmeg_s4a_series')) : ?>
                <p class="description" style="max-width:820px;">Import a couple more snapshots and a streams-over-time chart appears here.</p>
            <?php endif; ?>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px;max-width:1040px;">
                <?php
                $list = function ($title, $json, $key, $valkey, $limit = 6) use ($card, $lbl) {
                    $items = (array) json_decode((string) $json, true);
                    if (!$items) return;
                    $more = count($items) > $limit ? ' <span style="color:#8B90A0;font-weight:400;">(' . count($items) . ')</span>' : '';
                    echo '<div style="' . $card . ($limit > 8 ? 'max-height:360px;overflow:auto;' : '') . '"><div style="' . $lbl . 'margin-bottom:10px;">' . esc_html($title) . $more . '</div>';
                    foreach (array_slice($items, 0, $limit) as $it) {
                        if (is_array($it)) {
                            $name = (string) ($it[$key] ?? ''); $val = isset($it[$valkey]) ? number_format_i18n((int) $it[$valkey]) : '';
                        } else { $name = (string) $it; $val = ''; }
                        echo '<div style="display:flex;justify-content:space-between;gap:10px;padding:5px 0;border-bottom:1px solid rgba(255,255,255,.06);font-size:13px;"><span style="color:#F4F5F7;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' . esc_html($name) . '</span><span style="color:#8B90A0;font-variant-numeric:tabular-nums;">' . esc_html($val) . '</span></div>';
                    }
                    echo '</div>';
                };
                $list('Songs', $snap->top_songs, 'title', 'streams', 30);
                $list('Top playlists', $snap->top_playlists, 'name', 'streams');
                $list('Top active markets', $snap->top_countries, 'x', 'y');
                ?>
            </div>
        <?php else : ?>
            <div style="<?php echo $card; ?>max-width:820px;">No snapshots yet — paste your first S4A export below.</div>
        <?php endif; ?>

        <h2 style="margin-top:26px;">Import a snapshot</h2>
        <form method="post" style="max-width:820px;">
            <?php wp_nonce_field('lmeg_s4a', 'lmeg_s4a_nonce'); ?>
            <p class="description" style="margin:0 0 6px;">Paste the S4A JSON export (Claude produces this format, or your Spotify-tracker pipeline). One artist or an <code>artists</code> array.</p>
            <textarea name="s4a_json" rows="8" class="large-text code" placeholder='{"captured_at":"2026-09-05","period":"Last 28 days","artists":[{"name":"LOONY","streaming_stats_28d":{"monthly_listeners":183873,"streams":417940, …}}]}'></textarea>
            <p><button type="submit" class="button button-primary">Import</button></p>
        </form>

        <h2 style="margin-top:22px;">Automate it (push endpoint)</h2>
        <p class="description" style="max-width:820px;">Have your Spotify-tracker pipeline (or Porter Brain) <code>POST</code> the same JSON here on a schedule and it stays current, hands-off:</p>
        <p><code style="display:inline-block;background:#12141F;border:1px solid rgba(255,255,255,.12);border-radius:8px;padding:8px 12px;word-break:break-all;max-width:820px;"><?php echo esc_html($ingest_url); ?></code></p>
        <p class="description">Keep that token secret — anyone with it can write S4A snapshots. Regenerate by deleting the <code>lmeg_s4a_token</code> option.</p>
    </div>
    <?php
}
