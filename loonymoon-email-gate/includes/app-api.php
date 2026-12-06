<?php
/**
 * Fan app API — namespace fanloop/v1.
 *
 * The JSON the artist's native app (Expo) reads. Phase 1 is read-only content:
 *   GET /home            hero release, presales near the fan, current drop, featured Moments, latest releases
 *   GET /releases        the discography, newest first
 *   GET /releases/{id}   one release with tracklist, previews and listening links
 *   GET /shows           upcoming + recent dates, presale state, landmark stages
 *   GET /shows/{id}      one date
 *
 * Data comes from the same tables the website uses: lmeg_releases (anything
 * not 'draft') and lmeg_tour_dates. Accounts, presale claims, check-ins and
 * Moments land here in later phases; the response shapes already carry those
 * keys (empty) so the app does not change shape when they arrive.
 *
 * Landmark stages are the artist's history, not tour data. A theme supplies
 * them through the 'fanloop_app_landmarks' filter: [['title' => '', 'url' => ''], ...].
 */

if (!defined('ABSPATH')) exit;

add_action('rest_api_init', 'lmeg_app_rest_routes');
function lmeg_app_rest_routes() {
    $ns   = 'fanloop/v1';
    $open = '__return_true';
    register_rest_route($ns, '/home', ['methods' => 'GET', 'callback' => 'lmeg_app_rest_home', 'permission_callback' => $open]);
    register_rest_route($ns, '/releases', ['methods' => 'GET', 'callback' => 'lmeg_app_rest_releases', 'permission_callback' => $open]);
    register_rest_route($ns, '/releases/(?P<id>\d+)', ['methods' => 'GET', 'callback' => 'lmeg_app_rest_release', 'permission_callback' => $open]);
    register_rest_route($ns, '/shows', ['methods' => 'GET', 'callback' => 'lmeg_app_rest_shows', 'permission_callback' => $open]);
    register_rest_route($ns, '/shows/(?P<id>\d+)', ['methods' => 'GET', 'callback' => 'lmeg_app_rest_show', 'permission_callback' => $open]);
}

/* ---------------------------------------------------------------------------
 * Releases
 * ------------------------------------------------------------------------- */

/** Public releases, newest first. */
function lmeg_app_releases_public($limit = 200) {
    if (!function_exists('lmeg_releases_table')) return [];
    global $wpdb;
    $t = lmeg_releases_table();
    // Drafts with an open or upcoming app early-access window are shown too.
    $early = function_exists('lmeg_app_early_active_ids') ? array_map('intval', lmeg_app_early_active_ids()) : [];
    $or = $early ? ' OR id IN (' . implode(',', $early) . ')' : '';
    return (array) $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $t WHERE (status <> 'draft'$or) ORDER BY COALESCE(release_at, created_at) DESC, id DESC LIMIT %d",
        (int) $limit
    ));
}

/** Apple artwork at a given square size; other hosts pass through. */
function lmeg_app_artwork($url, $px) {
    $url = (string) $url;
    if ($url === '') return '';
    return preg_replace('#/\d+x\d+bb\.(jpe?g|png|webp)$#i', '/' . (int) $px . 'x' . (int) $px . 'bb.$1', $url);
}

/** "Babylon (feat. Northern Cree)" → ['Babylon', 'Northern Cree']. */
function lmeg_app_split_title($title) {
    $title = html_entity_decode((string) $title, ENT_QUOTES, 'UTF-8');
    if (preg_match('/^(.*?)\s*[\(\[](?:feat\.?|ft\.?|featuring)\s+([^\)\]]+)[\)\]]\s*(.*)$/iu', $title, $m)) {
        return [trim($m[1] . ($m[3] !== '' ? ' ' . $m[3] : '')), trim($m[2])];
    }
    return [$title, ''];
}

function lmeg_app_tracks($r) {
    $tl = json_decode((string) ($r->tracks ?? ''), true);
    if (!is_array($tl)) $tl = json_decode(stripslashes((string) ($r->tracks ?? '')), true);
    $out = [];
    foreach ((array) $tl as $i => $t) {
        if (!is_array($t)) continue;
        $out[] = [
            'n'           => (int) ($t['n'] ?? $i + 1),
            'title'       => html_entity_decode((string) ($t['title'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'duration_ms' => (int) ($t['ms'] ?? 0),
            'preview'     => (string) ($t['preview'] ?? $t['preview_url'] ?? ''),
        ];
    }
    return $out;
}

/** Single / EP / Album, from the title suffix or the track count. */
function lmeg_app_release_type($r, $tracks) {
    $title = (string) ($r->title ?? '');
    if (preg_match('/\b(single)\b/i', $title)) return 'Single';
    if (preg_match('/\bEP\b/', $title)) return 'EP';
    $n = count($tracks);
    if ($n === 0 || $n <= 3) return 'Single';
    if ($n <= 6) return 'EP';
    return 'Album';
}

/** Listening links, platform-keyed so the app can pick its buttons. */
function lmeg_app_links($r) {
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) ($r->links ?? '')) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '|') === false) continue;
        list($label, $url) = array_map('trim', explode('|', $line, 2));
        if (!preg_match('#^https?://#i', $url)) continue;
        $k = strtolower($label . ' ' . $url);
        $platform = 'other';
        if (strpos($k, 'spotify') !== false)                                   $platform = 'spotify';
        elseif (strpos($k, 'music.apple') !== false || strpos($k, 'apple') === 0) $platform = 'apple';
        elseif (strpos($k, 'youtube') !== false || strpos($k, 'youtu.be') !== false) $platform = 'youtube';
        elseif (strpos($k, 'bandcamp') !== false)                              $platform = 'bandcamp';
        elseif (strpos($k, 'soundcloud') !== false)                            $platform = 'soundcloud';
        elseif (strpos($k, 'tidal') !== false)                                 $platform = 'tidal';
        elseif (strpos($k, 'deezer') !== false)                                $platform = 'deezer';
        elseif (strpos($k, 'amazon') !== false)                                $platform = 'amazon';
        $out[] = ['platform' => $platform, 'label' => $label, 'url' => $url];
    }
    return $out;
}

/** One release as the app sees it. $full adds tracks, links and description. */
function lmeg_app_release_json($r, $full = false) {
    $tracks = lmeg_app_tracks($r);
    list($name, $feat) = lmeg_app_split_title($r->title ?? '');
    $preview = function_exists('lmeg_release_preview_for') ? lmeg_release_preview_for($r) : (string) ($r->preview_url ?? '');
    $date = !empty($r->release_at) ? substr((string) $r->release_at, 0, 10) : null;
    $out = [
        'id'         => (int) $r->id,
        'title'      => $name,
        'full_title' => html_entity_decode((string) $r->title, ENT_QUOTES, 'UTF-8'),
        'featuring'  => $feat,
        'type'       => lmeg_app_release_type($r, $tracks),
        'date'       => $date,
        'is_new'     => $date ? (strtotime($date) >= strtotime('-30 days', current_time('timestamp'))) : false,
        'artwork'    => lmeg_app_artwork($r->artwork_url ?? '', 600),
        'artwork_lg' => lmeg_app_artwork($r->artwork_url ?? '', 1200),
        'preview'    => (string) $preview,
        'track_count'=> count($tracks),
        'early'      => function_exists('lmeg_app_early_json') ? lmeg_app_early_json((int) $r->id) : null,
    ];
    if ($full) {
        $out['tracks']      = $tracks;
        $out['links']       = lmeg_app_links($r);
        $out['description'] = wp_strip_all_tags((string) ($r->description ?? ''));
        $out['share_url']   = function_exists('lmeg_release_public_url') ? lmeg_release_public_url($r) : '';
    }
    return $out;
}

function lmeg_app_rest_releases(WP_REST_Request $req) {
    $items = array_map('lmeg_app_release_json', lmeg_app_releases_public(200));
    return lmeg_app_response(['items' => $items, 'count' => count($items)]);
}

function lmeg_app_rest_release(WP_REST_Request $req) {
    $r = function_exists('lmeg_release_get') ? lmeg_release_get((int) $req['id']) : null;
    $early_open = $r && function_exists('lmeg_app_early_json') && lmeg_app_early_json((int) $r->id);
    if (!$r || ($r->status === 'draft' && !$early_open)) return new WP_Error('not_found', 'Release not found', ['status' => 404]);
    return lmeg_app_response(lmeg_app_release_json($r, true));
}

/* ---------------------------------------------------------------------------
 * Shows (lmeg_tour_dates — the table the website's tour list reads)
 * ------------------------------------------------------------------------- */

function lmeg_app_tour_table() {
    global $wpdb;
    return $wpdb->prefix . 'lmeg_tour_dates';
}

function lmeg_app_show_json($d) {
    $today = current_time('Y-m-d');
    $date  = substr((string) $d->show_date, 0, 10);
    $tickets = (string) ($d->ticket_url ?? '');
    if ($tickets !== '' && function_exists('lmeg_tour_tracked_url')) $tickets = lmeg_tour_tracked_url('tickets', $d);
    $presale = (string) ($d->presale_url ?? '');
    $presale_link = ($presale !== '' && function_exists('lmeg_tour_tracked_url')) ? lmeg_tour_tracked_url('presale', $d) : $presale;
    return [
        'id'       => (int) $d->id,
        'date'     => $date,
        'venue'    => (string) $d->venue,
        'city'     => (string) $d->city,
        'region'   => (string) ($d->region ?? ''),
        'place'    => trim($d->city . (!empty($d->region) ? ', ' . $d->region : '')),
        'status'   => (string) ($d->status ?? 'onsale'),
        'sold_out' => ($d->status ?? '') === 'soldout',
        'is_past'  => $date < $today,
        'is_today' => $date === $today,
        'tickets'  => $tickets,
        // An app presale (codes, window) wins; otherwise the plain presale link from Fanloop › Tour.
        'presale'  => (function_exists('lmeg_presale_for_show') && ($ps = lmeg_presale_for_show((int) $d->id)))
            ? lmeg_presale_json($ps, $GLOBALS['lmeg_app_fan'] ?? null)
            : ($presale !== '' ? [
                'state'        => 'link',
                'url'          => $presale_link,
                'members_only' => !empty($d->presale_members_only),
            ] : null),
        'moments_count' => function_exists('lmeg_app_moments_count') ? lmeg_app_moments_count((int) $d->id) : 0,
        'setlist'       => [],
    ];
}

function lmeg_app_shows_query($upcoming, $limit) {
    global $wpdb;
    $t = lmeg_app_tour_table();
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return [];
    $today = current_time('Y-m-d');
    $sql = $upcoming
        ? "SELECT * FROM $t WHERE show_date >= %s ORDER BY show_date ASC, id ASC LIMIT %d"
        : "SELECT * FROM $t WHERE show_date < %s ORDER BY show_date DESC, id DESC LIMIT %d";
    return (array) $wpdb->get_results($wpdb->prepare($sql, $today, (int) $limit));
}

function lmeg_app_landmarks() {
    // Fanloop › App settings wins; otherwise the theme's list.
    if (function_exists('lmeg_app_settings_landmarks')) {
        $own = lmeg_app_settings_landmarks();
        if ($own !== null) return $own;
    }
    $out = [];
    foreach ((array) apply_filters('fanloop_app_landmarks', []) as $l) {
        $l = (array) $l;
        $title = (string) ($l['title'] ?? $l[0] ?? '');
        if ($title === '') continue;
        $out[] = ['title' => $title, 'url' => (string) ($l['url'] ?? $l[1] ?? '')];
    }
    return $out;
}

function lmeg_app_rest_shows(WP_REST_Request $req) {
    return lmeg_app_response([
        'upcoming'  => array_map('lmeg_app_show_json', lmeg_app_shows_query(true, 100)),
        'past'      => array_map('lmeg_app_show_json', lmeg_app_shows_query(false, 12)),
        'landmarks' => lmeg_app_landmarks(),
    ]);
}

function lmeg_app_rest_show(WP_REST_Request $req) {
    global $wpdb;
    $t = lmeg_app_tour_table();
    $d = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $req['id']));
    if (!$d) return new WP_Error('not_found', 'Show not found', ['status' => 404]);
    $out = lmeg_app_show_json($d);
    return lmeg_app_response($out);
}

/* ---------------------------------------------------------------------------
 * Home
 * ------------------------------------------------------------------------- */

function lmeg_app_rest_home(WP_REST_Request $req) {
    $rels = lmeg_app_releases_public(7);
    $now  = current_time('Y-m-d');
    // Hero: an app early-access release (live, then counting down) wins;
    // otherwise the newest release that is out (a future-dated one waits its turn).
    $hero = null;
    foreach (['live', 'upcoming'] as $want) {
        foreach ($rels as $r) {
            $e = function_exists('lmeg_app_early_json') ? lmeg_app_early_json((int) $r->id) : null;
            if ($e && $e['state'] === $want) { $hero = $r; break 2; }
        }
    }
    if (!$hero) {
        foreach ($rels as $r) {
            if (empty($r->release_at) || substr($r->release_at, 0, 10) <= $now) { $hero = $r; break; }
        }
    }
    $latest = [];
    foreach ($rels as $r) {
        if ($hero && (int) $r->id === (int) $hero->id) continue;
        $latest[] = lmeg_app_release_json($r);
        if (count($latest) >= 6) break;
    }
    // Presales: upcoming dates with a presale link (Phase 3: real windows + distance from the fan's city).
    $presales = [];
    foreach (lmeg_app_shows_query(true, 20) as $d) {
        $sj = lmeg_app_show_json($d);
        if ($sj['presale'] && ($sj['presale']['state'] ?? '') !== 'ended') $presales[] = $sj;
    }
    $hero_json = $hero ? lmeg_app_release_json($hero, true) : null;
    if ($hero_json) {
        $hero_json['label'] = lmeg_app_release_type($hero, lmeg_app_tracks($hero)) === 'Single' ? 'New single' : 'New ' . strtolower(lmeg_app_release_type($hero, lmeg_app_tracks($hero)));
        $hero_json['label'] .= ($hero_json['date'] && $hero_json['date'] <= $now) ? ' · Out now' : '';
        if (!empty($hero_json['early'])) {
            $hero_json['label'] = $hero_json['early']['state'] === 'live' ? 'Hear it first · Only in the app' : 'Hear it first in the app';
        }
    }
    $next = lmeg_app_shows_query(true, 1);
    return lmeg_app_response([
        'artist'    => function_exists('lmeg_artist') ? lmeg_artist() : get_bloginfo('name'),
        'hero'      => $hero_json,
        'presales'  => $presales,
        'next_show' => $next ? lmeg_app_show_json($next[0]) : null,
        'drop'      => apply_filters('fanloop_app_drop', null), // Phase 4: Shopify app-only product
        'moments'   => function_exists('lmeg_app_moments_featured_recent') ? lmeg_app_moments_featured_recent() : null,
        'latest'    => $latest,
    ]);
}

/** JSON the phone must revalidate each time: early-access windows open and close on the minute. */
function lmeg_app_response($data) {
    $res = rest_ensure_response($data);
    $res->header('Cache-Control', 'no-cache, max-age=0');
    return $res;
}
