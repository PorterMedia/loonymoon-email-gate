<?php
if (!defined('ABSPATH')) exit;

/* ============================================================================
 * Fanloop — Releases hub
 * ----------------------------------------------------------------------------
 * One place to plan a release. A single form (built out across slices) creates
 * and keeps in sync: the Drop (countdown + notify + release-day broadcast), a
 * site release page, and one shop product with format variants. This file is
 * the scaffold — data model + admin list + create/edit form for the release
 * record itself. The cascade (drop / page / product) layers on next.
 * ========================================================================== */

if (!defined('LMEG_RELEASE_DB_VERSION')) define('LMEG_RELEASE_DB_VERSION', '6');

/** The page template release pages use — Elementor Full Width where Elementor
 *  is active, so the drop block renders full-bleed (no theme title band). */
function lmeg_release_page_template() {
    $tpl = defined('ELEMENTOR_VERSION') ? 'elementor_header_footer' : '';
    return apply_filters('lmeg_release_page_template', $tpl);
}

/** A clean, flat slug for a release page: the title slug, or title-lp when that
 *  bare slug is already used by another page (e.g. a self-titled album vs the
 *  artist's own page) — so we never get WordPress's "-3" fallbacks. */
function lmeg_release_page_slug($title, $exclude_id = 0) {
    global $wpdb;
    $base = sanitize_title($title) ?: 'release';
    $taken = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_name=%s AND post_status NOT IN ('trash','auto-draft') AND ID <> %d LIMIT 1",
        $base, (int) $exclude_id
    ));
    return $taken ? $base . '-lp' : $base;
}

function lmeg_releases_table() {
    global $wpdb;
    return $wpdb->prefix . 'lmeg_releases';
}

/* -------------------------------------------------------------------------
 * Data model — version-gated self-install (same pattern as presaves/wallet).
 * ---------------------------------------------------------------------- */
add_action('init', 'lmeg_releases_maybe_install', 1);
function lmeg_releases_maybe_install() {
    if (get_option('lmeg_release_db_version') === LMEG_RELEASE_DB_VERSION) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset = $wpdb->get_charset_collate();
    $t = lmeg_releases_table();
    dbDelta("CREATE TABLE $t (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(200) NOT NULL DEFAULT '',
        artwork_url VARCHAR(600) NOT NULL DEFAULT '',
        preview_url VARCHAR(600) NOT NULL DEFAULT '',
        apple_id BIGINT UNSIGNED DEFAULT NULL,
        release_at DATETIME DEFAULT NULL,
        description TEXT DEFAULT NULL,
        links TEXT DEFAULT NULL,
        formats TEXT DEFAULT NULL,
        tracks TEXT DEFAULT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'draft',
        drop_id BIGINT UNSIGNED DEFAULT NULL,
        product_id BIGINT UNSIGNED DEFAULT NULL,
        page_id BIGINT UNSIGNED DEFAULT NULL,
        created_at DATETIME DEFAULT NULL,
        updated_at DATETIME DEFAULT NULL,
        PRIMARY KEY (id),
        KEY status (status),
        KEY release_at (release_at)
    ) $charset;");

    // Backfill existing release pages: Elementor Full Width template + clean flat
    // slugs (fixing WordPress "-3" style fallbacks like loony-3 → loony-lp).
    $tpl  = lmeg_release_page_template();
    $rows = $wpdb->get_results("SELECT page_id, title FROM $t WHERE page_id IS NOT NULL AND page_id > 0");
    foreach ((array) $rows as $r) {
        $pid = (int) $r->page_id;
        if (!$pid || !get_post($pid)) continue;
        if ($tpl !== '') update_post_meta($pid, '_wp_page_template', $tpl);
        $want = lmeg_release_page_slug((string) $r->title, $pid);
        $cur  = get_post_field('post_name', $pid);
        if ($cur && $want && $cur !== $want) wp_update_post(['ID' => $pid, 'post_name' => $want]);
    }

    update_option('lmeg_release_db_version', LMEG_RELEASE_DB_VERSION);
}

/* -------------------------------------------------------------------------
 * Data helpers.
 * ---------------------------------------------------------------------- */
function lmeg_releases_all($limit = 200) {
    global $wpdb;
    $t = lmeg_releases_table();
    return $wpdb->get_results($wpdb->prepare("SELECT * FROM $t ORDER BY COALESCE(release_at, created_at) DESC, id DESC LIMIT %d", (int) $limit));
}

function lmeg_release_get($id) {
    global $wpdb;
    $t = lmeg_releases_table();
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $id));
}

/** Existing release for an Apple collection id — used so catalog imports don't duplicate. */
function lmeg_release_by_apple_id($apple_id) {
    global $wpdb;
    $apple_id = (int) $apple_id;
    if (!$apple_id) return null;
    $t = lmeg_releases_table();
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE apple_id = %d LIMIT 1", $apple_id));
}

/** Id of an existing release that matches this Apple id OR title (case/space-insensitive).
 *  The duplicate barrier: creators call this so the same album is never built twice —
 *  even when Apple hands back a different edition id for the same album. Returns 0 if none. */
function lmeg_release_find_existing($apple_id, $title) {
    global $wpdb;
    $t = lmeg_releases_table();
    $apple_id = (int) $apple_id;
    if ($apple_id) {
        $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE apple_id = %d LIMIT 1", $apple_id));
        if ($id) return $id;
    }
    $title = trim((string) $title);
    if ($title !== '') {
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $t WHERE LOWER(TRIM(title)) = %s LIMIT 1", strtolower($title)
        ));
        if ($id) return $id;
    }
    return 0;
}

/* -------------------------------------------------------------------------
 * Multi-service streaming links — from the artist + title, resolve Spotify
 * and Deezer to sit alongside the Apple Music link, so every release page
 * shows a button per service. Cached per (artist|title).
 * ---------------------------------------------------------------------- */

/** Deezer URL (keyless public API) for artist+title, or ''. Tries an album match
 *  first (albums/EPs), then falls back to a track search (singles) → its album. */
function lmeg_deezer_album_url($artist, $title) {
    $artist = trim((string) $artist); $title = trim((string) $title);
    if ($artist === '' || $title === '') return '';
    $match = function ($name) use ($artist) {
        $name = (string) $name;
        return $name !== '' && (stripos($name, $artist) !== false || stripos($artist, $name) !== false);
    };
    $get = function ($url) {
        $res = wp_remote_get($url, ['timeout' => 8, 'headers' => ['Accept' => 'application/json']]);
        if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) return [];
        $d = json_decode(wp_remote_retrieve_body($res), true);
        return $d['data'] ?? [];
    };
    // 1) Album match (albums / EPs).
    foreach ($get('https://api.deezer.com/search/album?limit=5&q=' . rawurlencode('artist:"' . $artist . '" album:"' . $title . '"')) as $al) {
        if (!empty($al['link']) && $match($al['artist']['name'] ?? '')) return (string) $al['link'];
    }
    // 2) Track fallback (singles) → the track's album, else the track link.
    foreach ($get('https://api.deezer.com/search?limit=8&q=' . rawurlencode($artist . ' ' . $title)) as $tr) {
        if (!$match($tr['artist']['name'] ?? '')) continue;
        if (!empty($tr['album']['link'])) return (string) $tr['album']['link'];
        if (!empty($tr['link']))          return (string) $tr['link'];
    }
    return '';
}

/** Spotify album URL via the site's Spotify app (client credentials), or ''. */
function lmeg_spotify_album_url($artist, $title) {
    $artist = trim((string) $artist); $title = trim((string) $title);
    if ($artist === '' || $title === '') return '';
    if (!function_exists('lmeg_spotify_configured') || !lmeg_spotify_configured()) return '';
    $r = lmeg_spotify_get('/search', ['q' => $artist . ' ' . $title, 'type' => 'album', 'limit' => 5]);
    if (is_wp_error($r) || !is_array($r)) return '';
    foreach (($r['albums']['items'] ?? []) as $al) {
        $an = $al['artists'][0]['name'] ?? '';
        if (!empty($al['external_urls']['spotify']) && stripos($an, $artist) !== false) return (string) $al['external_urls']['spotify'];
    }
    return '';
}

/** Streaming-links text (Spotify / Apple Music / Deezer) for a release — keeps
 *  any existing links, only fetching what's missing. Order: Spotify, Apple, Deezer. */
function lmeg_release_streaming_links($title, $apple_url = '', $existing = '') {
    $artist = function_exists('lmeg_artist') ? lmeg_artist() : '';
    $have = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) $existing) as $line) {
        if (strpos($line, '|') !== false) {
            list($l, $u) = array_map('trim', explode('|', $line, 2));
            if ($l !== '' && $u !== '') $have[$l] = $u;
        }
    }
    if ($apple_url !== '' && empty($have['Apple Music'])) $have['Apple Music'] = $apple_url;
    if ($artist !== '' && $title !== '') {
        if (empty($have['Spotify'])) { $s = lmeg_spotify_album_url($artist, $title); if ($s) $have['Spotify'] = $s; }
        if (empty($have['Deezer']))  { $z = lmeg_deezer_album_url($artist, $title);   if ($z) $have['Deezer']  = $z; }
        // YouTube Music — deterministic search link (no API key needed).
        if (empty($have['YouTube'])) $have['YouTube'] = 'https://music.youtube.com/search?q=' . rawurlencode($artist . ' ' . $title);
    }
    $out = [];
    foreach (['Spotify', 'Apple Music', 'YouTube', 'Deezer'] as $l) if (!empty($have[$l])) { $out[] = $l . ' | ' . $have[$l]; unset($have[$l]); }
    foreach ($have as $l => $u) $out[] = $l . ' | ' . $u;
    return implode("\n", $out);
}

/** Backfill: add Spotify + Deezer links to every release (idempotent), and
 *  re-sync each drop so the release page buttons update. Returns count updated. */
function lmeg_release_refresh_links() {
    global $wpdb;
    $t = lmeg_releases_table();
    $updated = 0;
    foreach (lmeg_releases_all(500) as $r) {
        // Throttle releases still needing Deezer so its public API doesn't rate-limit the batch.
        if (stripos((string) $r->links, 'deezer') === false) usleep(350000);
        $apple = '';
        foreach (preg_split('/\r\n|\r|\n/', (string) $r->links) as $ln) {
            if (stripos($ln, 'apple') !== false && strpos($ln, '|') !== false) $apple = trim(explode('|', $ln, 2)[1]);
        }
        $new = lmeg_release_streaming_links($r->title, $apple, (string) $r->links);
        $changed = ['updated_at' => current_time('mysql')];
        if ($new !== '' && $new !== (string) $r->links) $changed['links'] = $new;

        // Backfill the tracklist (song titles + per-track previews) from Apple.
        if (empty($r->tracks) && !empty($r->apple_id) && function_exists('lmeg_itunes_album_tracks')) {
            $tl = lmeg_itunes_album_tracks((int) $r->apple_id);
            if ($tl) {
                $changed['tracks'] = wp_json_encode($tl);
                if (empty($r->preview_url) && !empty($tl[0]['preview'])) $changed['preview_url'] = esc_url_raw($tl[0]['preview']);
            }
        }

        // The cover clip: one of the release's own tracks (fixes clips the old importer guessed wrong).
        $probe = clone $r;
        if (isset($changed['tracks'])) $probe->tracks = $changed['tracks'];
        if (isset($changed['preview_url'])) $probe->preview_url = $changed['preview_url'];
        $pv = (string) lmeg_release_preview_for($probe);
        if ($pv !== '' && $pv !== (string) $probe->preview_url) $changed['preview_url'] = esc_url_raw($pv);

        if (count($changed) > 1) {
            $wpdb->update($t, $changed, ['id' => $r->id]);
            $rel = lmeg_release_get($r->id);
            if ($rel && !empty($rel->drop_id)) lmeg_release_sync_drop($rel);
            $updated++;
        }
    }
    return $updated;
}

/** Delete a release and (by default) its linked WP page, drop and shop product. */
function lmeg_release_delete($id, $cascade = true) {
    global $wpdb;
    $id  = (int) $id;
    $rel = lmeg_release_get($id);
    if (!$rel) return false;
    if ($cascade) {
        if (!empty($rel->page_id) && get_post((int) $rel->page_id)) wp_delete_post((int) $rel->page_id, true);
        if (!empty($rel->drop_id)) $wpdb->delete(lmeg_drops_table(), ['id' => (int) $rel->drop_id]);
        if (!empty($rel->product_id)) $wpdb->delete($wpdb->prefix . 'lmeg_products', ['id' => (int) $rel->product_id]);
    }
    $wpdb->delete(lmeg_releases_table(), ['id' => $id]);
    return true;
}

/** Group releases that are the same release (same Apple id, or — when no Apple
 *  id — the same normalized title). Only returns groups with more than one row. */
function lmeg_release_dupe_groups() {
    $groups = [];
    foreach (lmeg_releases_all(1000) as $r) {
        // Group by normalized title — catches re-imports whether Apple returned
        // the same collection id or a different edition id (deluxe/remaster/region)
        // for the same album. Titleless rows fall back to their Apple id.
        $key = strtolower(trim(preg_replace('/\s+/', ' ', (string) $r->title)));
        if ($key === '') $key = 'aid:' . (int) $r->apple_id;
        $groups[$key][] = $r;
    }
    return array_values(array_filter($groups, function ($g) { return count($g) > 1; }));
}

/** How many release rows could be removed as duplicates (extras beyond one per group). */
function lmeg_release_dupe_count() {
    $n = 0;
    foreach (lmeg_release_dupe_groups() as $g) $n += count($g) - 1;
    return $n;
}

/** Remove duplicate releases, keeping the best copy of each (one with a live
 *  page wins; then the oldest/lowest-id — which usually holds the clean URL).
 *  Returns the number of duplicate releases removed. */
function lmeg_release_dedupe() {
    $removed = 0;
    foreach (lmeg_release_dupe_groups() as $g) {
        usort($g, function ($a, $b) {
            $ap = (!empty($a->page_id) && get_post((int) $a->page_id)) ? 1 : 0;
            $bp = (!empty($b->page_id) && get_post((int) $b->page_id)) ? 1 : 0;
            if ($ap !== $bp) return $bp - $ap;     // a release with a live page is kept
            return ((int) $a->id) - ((int) $b->id); // else the oldest (clean URL)
        });
        array_shift($g); // keep the first
        foreach ($g as $dupe) { if (lmeg_release_delete((int) $dupe->id, true)) $removed++; }
    }
    return $removed;
}

function lmeg_release_status_label($s) {
    $m = ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'released' => 'Released'];
    return $m[$s] ?? ucfirst((string) $s);
}

/** The release (if any) that owns a given drop — used by the drop page's buy CTA. */
function lmeg_release_for_drop($drop_id) {
    global $wpdb;
    $drop_id = (int) $drop_id;
    if (!$drop_id) return null;
    $t = lmeg_releases_table();
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE drop_id = %d ORDER BY id DESC LIMIT 1", $drop_id));
}

/** The linked pieces (drop / page / product) with their view + edit URLs. */
function lmeg_release_linked($rel) {
    $out = [];
    if (!empty($rel->drop_id)) {
        $drop = function_exists('lmeg_drop_get') ? lmeg_drop_get((int) $rel->drop_id) : null;
        $out['drop'] = [
            'short' => 'Drop', 'label' => 'Drop',
            'edit'  => admin_url('admin.php?page=lmeg-drops&edit=' . (int) $rel->drop_id),
            'view'  => ($drop && function_exists('lmeg_drop_url')) ? lmeg_drop_url($drop) : null,
        ];
    }
    if (!empty($rel->page_id)) {
        $out['page'] = [
            'short' => 'Page', 'label' => 'Release page',
            'edit'  => function_exists('get_edit_post_link') ? get_edit_post_link((int) $rel->page_id, '') : null,
            'view'  => function_exists('get_permalink') ? get_permalink((int) $rel->page_id) : null,
        ];
    }
    if (!empty($rel->product_id)) {
        $out['product'] = [
            'short' => 'Shop', 'label' => 'Shop product',
            'edit'  => admin_url('admin.php?page=lmeg-products&edit=' . (int) $rel->product_id),
            'view'  => null,
        ];
    }
    return $out;
}

/**
 * The clip a release's cover button plays. It is always one of the release's
 * own tracks when Apple gave us a tracklist: the track named like the release
 * (the title track); with no title track, a stored clip from one of its own
 * tracks, else the first track with a preview. A clip pasted by hand that is
 * not an Apple preview is always kept as it is.
 *
 * Before 3.270.2 the importer took the first hit of an iTunes *search* for
 * "artist + title", which was often another song (or another artist), so
 * stored preview_url values can be wrong; this corrects them at display time
 * and "Refresh links & tracklists" writes the corrected clip back.
 */
function lmeg_release_preview_for($r) {
    $stored = trim((string) ($r->preview_url ?? ''));
    $tl = json_decode((string) ($r->tracks ?? ''), true);
    if (!is_array($tl)) $tl = json_decode(stripslashes((string) ($r->tracks ?? '')), true);
    $own = [];
    foreach ((array) $tl as $t) {
        if (!is_array($t)) continue;
        $u = trim((string) ($t['preview'] ?? $t['preview_url'] ?? ''));
        if ($u !== '') $own[] = ['title' => (string) ($t['title'] ?? ''), 'preview' => $u];
    }
    if (!$own) return $stored;
    $is_apple = (bool) preg_match('#^https?://[^/]*(apple\.com|mzstatic\.com)/#i', $stored);
    if ($stored !== '' && !$is_apple) return $stored;
    // the title track, when the release has one
    $norm = function ($s) { return preg_replace('/[^a-z0-9]+/', '', strtolower(html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8'))); };
    $want = $norm(preg_replace('/\s+-\s+(single|ep)$/i', '', (string) ($r->title ?? '')));
    if ($want !== '') {
        foreach ($own as $o) if ($norm($o['title']) === $want) return $o['preview'];
        foreach ($own as $o) { $n = $norm($o['title']); if ($n !== '' && strpos($n, $want) === 0) return $o['preview']; }
    }
    // no title track: a stored clip from one of its own tracks stays, else the first clip
    $base = function ($u) { return strtolower((string) basename((string) parse_url($u, PHP_URL_PATH))); };
    if ($stored !== '') {
        foreach ($own as $o) if ($base($o['preview']) === $base($stored)) return $stored;
    }
    return $own[0]['preview'];
}

/** Public URL for a release: its WP release page, else its drop share link. */
function lmeg_release_public_url($rel) {
    if (!empty($rel->page_id) && function_exists('get_permalink')) {
        $u = get_permalink((int) $rel->page_id);
        if ($u) return $u;
    }
    if (!empty($rel->drop_id) && function_exists('lmeg_drop_get') && function_exists('lmeg_drop_url')) {
        $d = lmeg_drop_get((int) $rel->drop_id);
        if ($d) return lmeg_drop_url($d);
    }
    return '';
}

/* ---------------------------------------------------------------------------
 * [fanloop_releases] / [fanloop_carousel] — a horizontally-scrolling carousel
 * of releases. Drop it into any page; theme-agnostic (inherits text colour),
 * keyboard + touch friendly, prev/next arrows, snap scrolling, centred text.
 *   limit    — how many releases (default 12)
 *   heading  — title above the row (default "Releases")
 *   desktop  — cards visible at once on desktop (default 5)
 *   mobile   — cards visible at once on phones (default 2)
 *   info     — "basic" (artwork · title · date) or "full" (adds streaming-platform
 *              icon buttons — click-tracked through /lc/ when the release has a
 *              drop — and a "Release page" link)
 *   date     — true/false: show the release date (default true)
 *   icons    — "colour" (brand colours, default), "black" or "white" buttons
 *   card     — true/false: full-mode card background + border (false = transparent, no border)
 *   link     — true/false: the "Release page →" link in full mode (default true)
 *   arrows   — "sides" (centred left/right, default) or "top" (beside the heading)
 *   heading  — set to "none" to hide the heading row entirely
 *   loop     — true/false: infinite wrap-around in both directions (default true)
 *   layout   — "carousel" (default) or "grid": every release laid out in rows, no
 *              arrows, no scrolling — the full catalogue on a Music page
 *   columns  — grid columns on desktop (default 4; phones use `mobile`)
 *   kind     — "all" (default), "albums" (7+ tracks) or "singles" (fewer): split a
 *              catalogue into an Albums grid and a Singles & EPs grid
 *   preview  — true/false: a play button on the artwork that plays the release's
 *              30-second preview in place (default false)
 *   radius   — corner radius of the artwork and cards, e.g. "0" for square (default 14px)
 *   order    — "newest" (default) or "oldest"
 * ------------------------------------------------------------------------- */
add_shortcode('fanloop_releases', 'lmeg_shortcode_releases');
add_shortcode('fanloop_carousel', 'lmeg_shortcode_releases');

/** [name, brand colour, SVG glyph (24-viewBox, white)] for a streaming-link label. */
function lmeg_release_service_icon($label, $fg = '#fff') {
    $r = lmeg_release_service_icon_raw($label);
    if ($fg !== '#fff') $r[2] = str_replace('#fff', $fg, $r[2]);
    return $r;
}
function lmeg_release_service_icon_raw($label) {
    $k = strtolower(trim((string) $label));
    $stroke = 'stroke="#fff" fill="none" stroke-linecap="round" stroke-linejoin="round"';
    if (strpos($k, 'spotify') !== false)    return ['Spotify', '#1DB954', '<path d="M6.2 9.6c3.9-1.3 8.6-1 12 1.2" ' . $stroke . ' stroke-width="2.2"/><path d="M7 13c3.3-1 7-.7 10 1" ' . $stroke . ' stroke-width="2"/><path d="M8 16.3c2.5-.7 5.3-.5 7.5.8" ' . $stroke . ' stroke-width="1.8"/>'];
    if (strpos($k, 'apple') !== false || strpos($k, 'itunes') !== false) return ['Apple Music', '#FC3C44', '<path d="M17.5 4.3 9.5 6v9.2a2.7 2.7 0 1 0 1.6 2.5V9.4l5-1.1v5.3a2.7 2.7 0 1 0 1.6 2.5V4.3z" fill="#fff"/>'];
    if (strpos($k, 'youtube') !== false)    return ['YouTube Music', '#FF0000', '<circle cx="12" cy="12" r="7.5" ' . $stroke . ' stroke-width="1.8"/><path d="M10 8.8v6.4l5.2-3.2z" fill="#fff"/>'];
    if (strpos($k, 'deezer') !== false)     return ['Deezer', '#A238FF', '<path d="M4 15.5h3.5v2H4zM9 13h3.5v4.5H9zM14 10h3.5v7.5H14zM19 6.5h1.5v11H19z" fill="#fff"/><path d="M4 12.5h3.5v2H4zM9 10h3.5v2H9zM14 7h3.5v2H14z" fill="#fff" opacity=".75"/>'];
    if (strpos($k, 'amazon') !== false)     return ['Amazon Music', '#25D1DA', '<path d="M5 13.5c4.2 3.2 9.8 3.2 14 0" ' . $stroke . ' stroke-width="2.2"/><path d="M16.3 12.4l2.9.9-1 2.8" ' . $stroke . ' stroke-width="2"/><path d="M8.5 7.5h5" ' . $stroke . ' stroke-width="2.2"/>'];
    if (strpos($k, 'tidal') !== false)      return ['Tidal', '#0A0A0A', '<path d="M6 5.5 9 8.5 6 11.5 3 8.5zM12 5.5 15 8.5 12 11.5 9 8.5zM18 5.5 21 8.5 18 11.5 15 8.5zM12 11.5 15 14.5 12 17.5 9 14.5z" fill="#fff"/>'];
    if (strpos($k, 'soundcloud') !== false) return ['SoundCloud', '#FF5500', '<path d="M6 12v4.5M8.5 10.5v6M11 9v7.5M13.5 8v8.5" ' . $stroke . ' stroke-width="1.8"/><path d="M15.5 10.4a3 3 0 0 1 3.5 3 3 3 0 0 1-3 3.1h-.5z" fill="#fff"/>'];
    if (strpos($k, 'bandcamp') !== false)   return ['Bandcamp', '#1DA0C3', '<path d="M4 17h9.5l6.5-10H10.5z" fill="#fff"/>'];
    return [$k !== '' ? ucwords($k) : 'Listen', '#6B7280', '<path d="M10 14a3.5 3.5 0 0 0 5 0l3-3a3.5 3.5 0 0 0-5-5l-1.2 1.2" ' . $stroke . ' stroke-width="1.8"/><path d="M14 10a3.5 3.5 0 0 0-5 0l-3 3a3.5 3.5 0 0 0 5 5l1.2-1.2" ' . $stroke . ' stroke-width="1.8"/>'];
}

/** Streaming buttons for a release: [{label, href}]. Prefers the drop's links
 *  (click-tracked through /lc/…), falling back to the release's own "Label | URL" lines. */
function lmeg_release_link_buttons($r) {
    $out = [];
    if (!empty($r->drop_id) && function_exists('lmeg_drop_get') && function_exists('lmeg_drop_links') && function_exists('lmeg_link_click_url')) {
        $d = lmeg_drop_get((int) $r->drop_id);
        if ($d) foreach (lmeg_drop_links($d) as $i => $l) {
            if (!is_array($l) || empty($l['url'])) continue;
            $out[] = ['label' => (string) ($l['label'] ?? $l['name'] ?? ''), 'href' => lmeg_link_click_url((int) $d->id, (int) $i)];
        }
    }
    if (!$out) foreach (preg_split('/\r\n|\r|\n/', (string) ($r->links ?? '')) as $line) {
        if (strpos($line, '|') === false) continue;
        list($l, $u) = array_map('trim', explode('|', $line, 2));
        if ($l !== '' && $u !== '') $out[] = ['label' => $l, 'href' => $u];
    }
    return $out;
}

function lmeg_shortcode_releases($atts = []) {
    $atts = shortcode_atts([
        'limit' => 12, 'heading' => '', 'info' => 'basic', 'desktop' => 5, 'mobile' => 2,
        'date' => 'true', 'icons' => 'colour', 'card' => 'true', 'link' => 'true', 'arrows' => 'sides', 'loop' => 'true',
        'layout' => 'carousel', 'columns' => 4, 'kind' => 'all', 'preview' => 'false', 'radius' => '14px', 'order' => 'newest',
        'exclude' => '',
    ], $atts, 'fanloop_releases');
    $exclude = array_filter(array_map('intval', explode(',', (string) $atts['exclude'])));
    $on   = function ($v) { return !in_array(strtolower(trim((string) $v)), ['0', 'false', 'no', 'off', 'none', 'hide'], true); };
    $full = strtolower(trim((string) $atts['info'])) === 'full';
    $grid = strtolower(trim((string) $atts['layout'])) === 'grid';
    $dn = $grid ? max(1, min(8, (int) $atts['columns'])) : max(1, min(8, (int) $atts['desktop']));
    $mn = max(1, min(4, (int) $atts['mobile']));
    $kind      = strtolower(trim((string) $atts['kind']));
    $with_prev = $on($atts['preview']);
    $radius    = preg_match('/^\d+(\.\d+)?(px|rem|em|%)?$/', trim((string) $atts['radius'])) ? trim((string) $atts['radius']) : '14px';
    if (preg_match('/^\d+(\.\d+)?$/', $radius)) $radius .= 'px';
    $oldest    = strtolower(trim((string) $atts['order'])) === 'oldest';
    $show_date = $on($atts['date']);
    $show_link = $on($atts['link']);
    $card_on   = $on($atts['card']);
    $icons     = strtolower(trim((string) $atts['icons']));
    if (!in_array($icons, ['colour', 'color', 'black', 'white'], true)) $icons = 'colour';
    $sides     = strtolower(trim((string) $atts['arrows'])) !== 'top';
    $heading   = (string) $atts['heading'];
    $show_head = strtolower(trim($heading)) !== 'none';
    global $wpdb;
    $t = lmeg_releases_table();
    $limit = max(1, (int) $atts['limit']);
    $rows = $wpdb->get_results(
        "SELECT * FROM $t WHERE artwork_url <> '' AND status <> 'draft'"
        . ($exclude ? ' AND id NOT IN (' . implode(',', $exclude) . ')' : '') . "
         ORDER BY COALESCE(release_at, created_at) " . ($oldest ? 'ASC' : 'DESC') . " LIMIT " . ($kind === 'albums' || $kind === 'singles' ? 500 : $limit)
    );
    if ($kind === 'albums' || $kind === 'singles') {
        // an album is anything with seven or more tracks; everything else is a single or an EP
        $rows = array_values(array_filter((array) $rows, function ($r) use ($kind) {
            $tl = json_decode((string) ($r->tracks ?? ''), true);
            $n  = is_array($tl) ? count($tl) : 0;
            return $kind === 'albums' ? $n >= 7 : $n < 7;
        }));
        $rows = array_slice($rows, 0, $limit);
    }
    if (!$rows) return '';
    $loop = !$grid && $on($atts['loop']) && count($rows) > 1;

    static $n = 0; $n++; $id = 'lmeg-rc-' . $n;
    static $css_done = false;
    $nav = '<button type="button" class="lmeg-rc__btn" data-dir="-1" aria-label="Previous">&#8249;</button><button type="button" class="lmeg-rc__btn" data-dir="1" aria-label="Next">&#8250;</button>';

    ob_start();
    if (!$css_done) : $css_done = true; ?>
    <style>
      .lmeg-rc{position:relative;margin:24px 0;font-family:inherit;color:inherit;--rc-n:5;--rc-m:2;--rc-gap:16px;}
      .lmeg-rc__head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 12px;}
      .lmeg-rc__head h3{margin:0;font-size:1.25rem;font-weight:700;letter-spacing:-.01em;}
      .lmeg-rc__nav{display:flex;gap:8px;}
      .lmeg-rc__btn{width:36px;height:36px;border-radius:999px;border:1px solid currentColor;background:transparent;color:inherit;opacity:.7;cursor:pointer;font-size:16px;line-height:1;display:inline-flex;align-items:center;justify-content:center;transition:opacity .2s,transform .2s;padding:0;}
      .lmeg-rc__btn:hover{opacity:1;transform:scale(1.06);}
      .lmeg-rc__btn[disabled]{opacity:.2;cursor:default;transform:none;}
      .lmeg-rc__body{position:relative;}
      .lmeg-rc--sides .lmeg-rc__body{padding:0 22px;}
      .lmeg-rc--sides .lmeg-rc__btn{position:absolute;top:50%;transform:translateY(-50%);z-index:2;width:40px;height:40px;background:rgba(0,0,0,.55);color:#fff;border:1px solid rgba(255,255,255,.35);opacity:.9;font-size:20px;box-shadow:0 6px 18px rgba(0,0,0,.25);}
      .lmeg-rc--sides .lmeg-rc__btn:hover{opacity:1;transform:translateY(-50%) scale(1.06);}
      .lmeg-rc--sides .lmeg-rc__btn[disabled]{opacity:.25;transform:translateY(-50%);}
      .lmeg-rc--sides .lmeg-rc__btn[data-dir="-1"]{left:0;} .lmeg-rc--sides .lmeg-rc__btn[data-dir="1"]{right:0;}
      .lmeg-rc__track{display:flex;gap:var(--rc-gap);overflow-x:auto;scroll-behavior:smooth;scroll-snap-type:x mandatory;padding:4px 2px 14px;-webkit-overflow-scrolling:touch;scrollbar-width:none;}
      .lmeg-rc__track::-webkit-scrollbar{display:none;}
      .lmeg-rc__item{flex:0 0 auto;width:calc((100% - (var(--rc-n) - 1) * var(--rc-gap)) / var(--rc-n));scroll-snap-align:start;text-decoration:none;color:inherit;text-align:center;box-sizing:border-box;}
      .lmeg-rc__link{display:block;text-decoration:none;color:inherit;}
      .lmeg-rc__art{position:relative;width:100%;aspect-ratio:1/1;border-radius:14px;overflow:hidden;background:rgba(127,127,127,.12);box-shadow:0 10px 30px rgba(0,0,0,.18);}
      .lmeg-rc__art img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .3s ease;}
      .lmeg-rc__item:hover .lmeg-rc__art img{transform:scale(1.05);}
      .lmeg-rc__play{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;opacity:0;transition:opacity .2s;background:rgba(0,0,0,.28);}
      .lmeg-rc__item:hover .lmeg-rc__play{opacity:1;}
      .lmeg-rc__play span{width:46px;height:46px;border-radius:999px;background:rgba(255,255,255,.92);color:#111;display:flex;align-items:center;justify-content:center;font-size:18px;padding-left:3px;}
      .lmeg-rc__t{margin:10px 4px 1px;font-weight:600;font-size:15px;line-height:1.25;}
      .lmeg-rc__d{margin:0 4px;font-size:12.5px;opacity:.6;}
      .lmeg-rc--full.lmeg-rc--card .lmeg-rc__item{background:rgba(127,127,127,.08);border:1px solid rgba(127,127,127,.22);border-radius:16px;padding:10px 10px 12px;}
      .lmeg-rc__svc{display:flex;justify-content:center;gap:8px;flex-wrap:wrap;margin:10px 0 0;}
      .lmeg-rc__svc a{width:34px;height:34px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;box-shadow:0 0 0 1px rgba(127,127,127,.25);transition:transform .15s;}
      .lmeg-rc__svc a:hover{transform:scale(1.1);}
      .lmeg-rc__svc svg{width:20px;height:20px;display:block;}
      .lmeg-rc__more{display:inline-block;margin:10px 0 0;font-size:12.5px;font-weight:600;opacity:.75;text-decoration:none;color:inherit;}
      .lmeg-rc__more:hover{opacity:1;}
      @media(max-width:640px){.lmeg-rc{--rc-gap:12px;}.lmeg-rc__item{width:calc((100% - (var(--rc-m) - 1) * var(--rc-gap)) / var(--rc-m));}.lmeg-rc--sides .lmeg-rc__body{padding:0 16px;}.lmeg-rc--sides .lmeg-rc__btn{width:34px;height:34px;}}
      .lmeg-rc__art,.lmeg-rc--full.lmeg-rc--card .lmeg-rc__item{border-radius:var(--rc-r,14px);}
      .lmeg-rc--grid .lmeg-rc__body{padding:0;}
      .lmeg-rc--grid .lmeg-rc__track{display:grid;grid-template-columns:repeat(var(--rc-n),minmax(0,1fr));gap:calc(var(--rc-gap) + 10px) var(--rc-gap);overflow:visible;scroll-snap-type:none;padding:4px 0 8px;}
      .lmeg-rc--grid .lmeg-rc__item{width:auto;}
      @media(max-width:640px){.lmeg-rc--grid .lmeg-rc__track{grid-template-columns:repeat(var(--rc-m),minmax(0,1fr));}}
      .lmeg-rc__pv{position:absolute;right:10px;bottom:10px;z-index:2;}
      .lmeg-rc__pv .flp-preview-btn{width:44px;height:44px;border-radius:50%;border:0;background:rgba(255,255,255,.94);color:#111;cursor:pointer;display:grid;place-items:center;padding:0;box-shadow:0 6px 18px rgba(0,0,0,.3);transition:transform .15s;}
      .lmeg-rc__pv .flp-preview-btn:hover{transform:scale(1.08);}
      .lmeg-rc__pv .flp-preview-btn svg{width:16px;height:16px;}
      .lmeg-rc__pv .flp-preview-fill{position:absolute;left:0;right:0;bottom:-10px;height:3px;width:0;background:#fff;}
      .lmeg-rc--pv .lmeg-rc__play{display:none;}
      .lmeg-rc__art .flp-preview-fill{position:absolute;left:0;bottom:0;height:3px;width:0;background:#fff;transition:width .15s linear;}
    </style>
    <?php endif; ?>
    <!-- fanloop releases <?php echo esc_html(LMEG_VERSION); ?> -->
    <div class="lmeg-rc<?php echo $full ? ' lmeg-rc--full' : ''; echo $card_on ? ' lmeg-rc--card' : ' lmeg-rc--nocard'; echo $grid ? ' lmeg-rc--grid' : ($sides ? ' lmeg-rc--sides' : ' lmeg-rc--top'); echo $with_prev ? ' lmeg-rc--pv' : ''; ?>" id="<?php echo esc_attr($id); ?>" data-loop="<?php echo $loop ? '1' : '0'; ?>" style="--rc-n:<?php echo (int) $dn; ?>;--rc-m:<?php echo (int) $mn; ?>;--rc-r:<?php echo esc_attr($radius); ?>;">
        <?php if ($show_head || (!$sides && !$grid)) : ?>
        <div class="lmeg-rc__head">
            <h3><?php echo $show_head ? esc_html($heading !== '' ? $heading : 'Releases') : ''; ?></h3>
            <?php if (!$sides && !$grid) : ?><div class="lmeg-rc__nav"><?php echo $nav; ?></div><?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="lmeg-rc__body">
        <?php if ($sides && !$grid) echo $nav; ?>
        <div class="lmeg-rc__track">
            <?php foreach ($rows as $r) :
                $url  = lmeg_release_public_url($r);
                $date = ($show_date && !empty($r->release_at)) ? date_i18n('M j, Y', strtotime($r->release_at)) : '';
                $pv = '';
                $pv_url = trim((string) lmeg_release_preview_for($r));
                if ($with_prev && $pv_url === '' && !empty($r->tracks)) {
                    // no release preview set: the first track that has one stands in
                    $tl = json_decode((string) $r->tracks, true);
                    if (!is_array($tl)) $tl = json_decode(stripslashes((string) $r->tracks), true);
                    foreach ((array) $tl as $t) {
                        $cand = is_array($t) ? (string) ($t['preview'] ?? $t['preview_url'] ?? '') : '';
                        if ($cand !== '') { $pv_url = $cand; break; }
                    }
                    if (isset($_GET['fl_debug'])) echo '<!-- fl tracks: ' . esc_html(substr((string) $r->tracks, 0, 160)) . ' | pv: ' . esc_html($pv_url) . ' -->';
                }
                if ($with_prev && $pv_url !== '' && filter_var($pv_url, FILTER_VALIDATE_URL)) {
                    $ic = function_exists('lmeg_store_icon') ? lmeg_store_icon('play', 16, ['fill' => true, 'style' => 'margin-left:2px']) : '&#9654;';
                    $pv = '<span class="lmeg-rc__pv flp-preview"><button type="button" class="flp-preview-btn" aria-label="' . esc_attr('Play a preview of ' . $r->title) . '" aria-pressed="false">' . $ic . '</button>'
                        . '<audio class="flp-preview-audio" preload="none" src="' . esc_url($pv_url) . '"></audio></span>';
                }
                // Apple artwork comes as 600x600; a 400px copy is plenty for a card, the 600 serves sharp screens
                $art  = (string) $r->artwork_url;
                $art4 = preg_replace('#/600x600bb\.(jpe?g|png)$#i', '/400x400bb.$1', $art);
                $srcset = ($art4 !== $art) ? ' srcset="' . esc_url($art4) . ' 400w, ' . esc_url($art) . ' 600w" sizes="(max-width: 640px) 50vw, ' . (int) round(100 / max(1, $dn)) . 'vw"' : '';
                $inner = '<div class="lmeg-rc__art' . ($pv ? ' flp-preview' : '') . '"><img src="' . esc_url($art4 !== $art ? $art4 : $art) . '"' . $srcset . ' alt="' . esc_attr($r->title) . '" loading="lazy" decoding="async" width="600" height="600" />'
                       . ($url && !$pv ? '<div class="lmeg-rc__play"><span>&#9654;</span></div>' : '') . ($pv ? $pv . '<div class="flp-preview-fill"></div>' : '') . '</div>'
                       . '<div class="lmeg-rc__t">' . esc_html($r->title) . '</div>'
                       . ($date ? '<div class="lmeg-rc__d">' . esc_html($date) . '</div>' : '');
                if ($full) :
                    $btns = lmeg_release_link_buttons($r); ?>
                <div class="lmeg-rc__item">
                    <?php echo $url ? '<a href="' . esc_url($url) . '" class="lmeg-rc__link">' . $inner . '</a>' : '<div class="lmeg-rc__link">' . $inner . '</div>'; ?>
                    <?php if ($btns) : ?>
                    <div class="lmeg-rc__svc">
                        <?php foreach ($btns as $b) :
                            $fg = ($icons === 'white') ? '#111111' : '#ffffff';
                            list($name, $bg, $glyph) = lmeg_release_service_icon($b['label'], $fg);
                            if ($icons === 'black') $bg = '#111111'; elseif ($icons === 'white') $bg = '#ffffff'; ?>
                        <a href="<?php echo esc_url($b['href']); ?>" target="_blank" rel="noopener" title="<?php echo esc_attr('Listen on ' . $name); ?>" aria-label="<?php echo esc_attr('Listen on ' . $name); ?>" style="background:<?php echo esc_attr($bg); ?>;"><svg viewBox="0 0 24 24" aria-hidden="true"><?php echo $glyph; ?></svg></a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    <?php if ($url && $show_link) : ?><a class="lmeg-rc__more" href="<?php echo esc_url($url); ?>">Release page &rarr;</a><?php endif; ?>
                </div>
                <?php else :
                    $tag  = $url ? 'a' : 'div';
                    $href = $url ? ' href="' . esc_url($url) . '"' : '';
                    echo '<' . $tag . $href . ' class="lmeg-rc__item">' . $inner . '</' . $tag . '>';
                endif;
            endforeach; ?>
        </div>
        </div>
    </div>
    <?php if ($with_prev && function_exists('lmeg_preview_shared_js')) echo lmeg_preview_shared_js(); ?>
    <?php if (!$grid) : ?>
    <script>
    (function(){
        var root=document.getElementById('<?php echo esc_js($id); ?>'); if(!root)return;
        var track=root.querySelector('.lmeg-rc__track');
        var btns=root.querySelectorAll('.lmeg-rc__btn');
        var loop=root.getAttribute('data-loop')==='1';
        var items=Array.prototype.slice.call(track.children);
        var realStart=0, setW=0, normalize=null;
        function gap(){ return parseFloat(getComputedStyle(track).columnGap||getComputedStyle(track).gap)||16; }
        function step(){ var it=track.querySelector('.lmeg-rc__item'); return it ? it.getBoundingClientRect().width + gap() : Math.max(track.clientWidth*0.8, 206); }
        function jump(x){ var sb=track.style.scrollBehavior; track.style.scrollBehavior='auto'; track.scrollLeft=x; track.style.scrollBehavior=sb; }
        if(loop && items.length>1){
            // Infinite: a full copy of the row on each side; when the user scrolls
            // into a copy we jump (instantly, no animation) to the same spot in the real row.
            var before=document.createDocumentFragment(), after=document.createDocumentFragment();
            items.forEach(function(it){ var c=it.cloneNode(true); c.setAttribute('aria-hidden','true'); c.setAttribute('data-clone','1'); after.appendChild(c); });
            items.forEach(function(it){ var c=it.cloneNode(true); c.setAttribute('aria-hidden','true'); c.setAttribute('data-clone','1'); before.appendChild(c); });
            track.insertBefore(before, track.firstChild); track.appendChild(after);
            var measure=function(){ var tr=track.getBoundingClientRect(); var r0=items[0].getBoundingClientRect(); realStart=r0.left - tr.left + track.scrollLeft; setW=track.children[items.length*2].getBoundingClientRect().left - r0.left; };
            normalize=function(){ var s=track.scrollLeft; if(s < realStart - 1){ jump(s+setW); } else if(s >= realStart + setW - 1){ jump(s-setW); } };
            measure(); jump(realStart);
            if('onscrollend' in window){ track.addEventListener('scrollend', normalize); }
            else { var t=null; track.addEventListener('scroll', function(){ clearTimeout(t); t=setTimeout(normalize,90); }, {passive:true}); }
            window.addEventListener('resize', function(){ var idx=Math.round((track.scrollLeft-realStart)/step()); measure(); jump(realStart+idx*step()); });
        }
        // Arrows move by logical position (not relative scrollBy) so rapid clicks queue up instead of being swallowed mid-animation.
        var pos=0, settle=null;
        function posFromScroll(){ pos=Math.round((track.scrollLeft-realStart)/step()); }
        btns.forEach(function(b){ b.addEventListener('click',function(){ if(normalize){ normalize(); } if(settle===null) posFromScroll(); pos+=parseInt(b.getAttribute('data-dir'),10); if(!loop) pos=Math.max(0,pos); clearTimeout(settle); settle=setTimeout(function(){ settle=null; },600); track.scrollTo({left:realStart+pos*step(),behavior:'smooth'}); }); });
        function sync(){ if(settle===null) posFromScroll(); if(loop) return; var s=track.scrollLeft, max=track.scrollWidth-track.clientWidth-2;
            btns.forEach(function(b){ var d=parseInt(b.getAttribute('data-dir'),10); b.disabled = d<0 ? s<=2 : s>=max; }); }
        track.addEventListener('scroll',sync,{passive:true}); window.addEventListener('resize',sync); sync();
    })();
    </script>
    <?php endif; ?>
    <?php
    return ob_get_clean();
}

/* ---------------------------------------------------------------------------
 * "More releases" under a release page: the rest of the catalogue, drawn with
 * the same grid as [fanloop_releases], so a fan keeps browsing. Off unless the
 * site switches it on:
 *   add_filter('lmeg_release_more', '__return_true');
 *   add_filter('lmeg_release_more_atts', fn($a) => $a + ['icons' => 'black']);   // any [fanloop_releases] attribute
 *   add_filter('lmeg_release_more_heading', fn() => 'More from the band');
 * ------------------------------------------------------------------------- */
add_action('lmeg_drop_after', 'lmeg_release_more_releases', 20, 2);
function lmeg_release_more_releases($drop, $released) {
    if (!apply_filters('lmeg_release_more', false, $drop)) return;
    $current = function_exists('lmeg_release_for_drop') ? lmeg_release_for_drop((int) $drop->id) : null;
    $atts = apply_filters('lmeg_release_more_atts', [
        'layout' => 'grid', 'info' => 'full', 'columns' => 4, 'mobile' => 2, 'date' => 'false', 'card' => 'false',
        'preview' => 'true', 'link' => 'true', 'heading' => 'none', 'limit' => 60,
    ], $drop);
    if ($current) $atts['exclude'] = (string) $current->id;
    $heading = (string) apply_filters('lmeg_release_more_heading', 'More releases', $drop);
    $grid = lmeg_shortcode_releases($atts);
    if ($grid === '') return;
    echo '<section class="lmeg-more-releases" aria-label="' . esc_attr($heading) . '">'
        . ($heading !== '' ? '<h2 class="lmeg-more-releases__h">' . esc_html($heading) . '</h2>' : '')
        . $grid . '</section>';
    static $css = false;
    if (!$css) { $css = true; echo '<style>.lmeg-more-releases{max-width:1180px;margin:56px auto 72px;padding:0 20px}.lmeg-more-releases__h{text-align:center;margin:0 0 20px;font-size:26px;letter-spacing:.02em;text-transform:uppercase}</style>'; }
}

/** Small coloured status pill for the admin list. */
function lmeg_release_status_pill($s) {
    $c = ['draft' => '#6b7280', 'scheduled' => '#2563eb', 'released' => '#15803d'];
    $bg = ['draft' => '#f3f4f6', 'scheduled' => '#eff6ff', 'released' => '#f0fdf4'];
    $col = $c[$s] ?? '#374151'; $back = $bg[$s] ?? '#f3f4f6';
    return '<span style="display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700;color:' . $col . ';background:' . $back . '">' . esc_html(lmeg_release_status_label($s)) . '</span>';
}

/* -------------------------------------------------------------------------
 * Admin — submenu + list/form page.
 * ---------------------------------------------------------------------- */
add_action('admin_menu', 'lmeg_releases_admin_menu', 28);
function lmeg_releases_admin_menu() {
    add_submenu_page('lmeg', 'Releases', 'Releases', 'manage_options', 'lmeg-releases', 'lmeg_releases_admin_page');
}

function lmeg_releases_admin_page() {
    if (!current_user_can('manage_options')) return;

    // Save (create / edit the release record).
    $notice = '';
    if (($_POST['lmeg_release_action'] ?? '') === 'save' && check_admin_referer('lmeg_release_save', 'lmeg_release_nonce')) {
        lmeg_release_save_from_post();
        $notice = '<div class="notice notice-success"><p>Release saved.</p></div>';
        $_GET = [];
    }
    // Backfill Spotify + Deezer links across every release.
    if (($_POST['lmeg_release_action'] ?? '') === 'refresh_links' && check_admin_referer('lmeg_refresh_links', 'lmeg_refresh_nonce')) {
        $n = lmeg_release_refresh_links();
        $notice = '<div class="notice notice-success"><p>Added streaming links to <strong>' . (int) $n . '</strong> release(s) — Spotify &amp; Deezer now sit alongside Apple Music.</p></div>';
        $_GET = [];
    }

    if (($_POST['lmeg_release_action'] ?? '') === 'dedupe' && check_admin_referer('lmeg_dedupe', 'lmeg_dedupe_nonce')) {
        $n = lmeg_release_dedupe();
        $notice = '<div class="notice notice-success"><p>Removed <strong>' . (int) $n . '</strong> duplicate release' . ($n === 1 ? '' : 's')
                . ' — kept one clean copy of each and deleted the extra drops, pages and shop products.</p></div>';
        $_GET = [];
    }

    // Catalog import — "find" re-renders the import screen; "import" builds them.
    $import_stage = false;
    if (isset($_POST['lmeg_import_action']) && check_admin_referer('lmeg_import', 'lmeg_import_nonce')) {
        if ($_POST['lmeg_import_action'] === 'import') {
            list($c, $s) = lmeg_release_import_selected();
            $notice = '<div class="notice notice-success"><p>Built <strong>' . (int) $c . '</strong> release' . ($c === 1 ? '' : 's')
                    . ($s ? ' &middot; skipped ' . (int) $s . ' already in Fanloop' : '')
                    . '. Each got a drop, a release page and a shop product.</p></div>';
            $_GET = [];
        } else {
            $import_stage = true; // 'find' or the artist switcher
        }
    }

    $action = isset($_GET['action']) ? sanitize_key($_GET['action']) : '';
    if ($import_stage) $action = 'import';
    $edit   = isset($_GET['edit']) ? lmeg_release_get((int) $_GET['edit']) : null;
    // ?demo=1: on the list → the sample release; on an edit view → THIS release
    // with the analytics panel filled with sample data (preview the layout).
    $demo_req = !empty($_GET['demo']);
    if ($demo_req && !$edit && function_exists('lmeg_releases_render_demo')) $action = 'demo';

    echo '<div class="wrap">';
    echo '<h1 style="margin-bottom:6px;">Releases</h1>';
    echo $notice;

    if ($action !== 'new' && $action !== 'import' && $action !== 'demo' && !$edit) {
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:12px 0 2px;">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=lmeg-releases&action=new')) . '" class="button button-primary">New release</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=lmeg-releases&action=import')) . '" class="button">Import from Apple Music</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=lmeg-releases&demo=1')) . '" class="button">Preview with demo data</a>';
        echo '<form method="post" style="margin:0;">';
        wp_nonce_field('lmeg_refresh_links', 'lmeg_refresh_nonce');
        echo '<input type="hidden" name="lmeg_release_action" value="refresh_links">';
        echo '<button class="button" onclick="return confirm(\'Fetch streaming links + tracklists for every release? This can take a moment.\');">&#8635; Refresh links &amp; tracklists</button>';
        echo '</form>';
        $dupes = function_exists('lmeg_release_dupe_count') ? lmeg_release_dupe_count() : 0;
        if ($dupes > 0) {
            echo '<form method="post" style="margin:0;">';
            wp_nonce_field('lmeg_dedupe', 'lmeg_dedupe_nonce');
            echo '<input type="hidden" name="lmeg_release_action" value="dedupe">';
            echo '<button class="button" style="border-color:#F87171;color:#F87171;" onclick="return confirm(\'Remove ' . (int) $dupes . ' duplicate release(s)? Fanloop keeps ONE clean copy of each and permanently deletes the extra release pages, drops and shop products. This cannot be undone.\');">&#128465; Remove ' . (int) $dupes . ' duplicate' . ($dupes === 1 ? '' : 's') . '</button>';
            echo '</form>';
        }
        echo '</div>';
        echo '<p class="description" style="margin:2px 0 18px;">Fills in Spotify, Apple Music, YouTube &amp; Deezer links and imports each release&rsquo;s <strong>tracklist</strong> (song titles + 30-sec previews) from Apple Music &mdash; your custom links are left untouched.</p>';
    }

    if ($action === 'demo') {
        lmeg_releases_render_demo();
    } elseif ($action === 'import') {
        lmeg_releases_render_import();
    } elseif ($action === 'new' || $edit) {
        lmeg_releases_render_form($edit, $demo_req && $edit);
    } else {
        lmeg_releases_render_list();
    }
    echo '</div>';
}

/** Persist the release record from $_POST, then cascade to the drop, page and
 *  product (creating or updating the linked rows). Returns the release id. */
function lmeg_release_save_from_post() {
    global $wpdb;
    $t   = lmeg_releases_table();
    $now = current_time('mysql');
    $id  = (int) ($_POST['release_id'] ?? 0);
    $prev = $id ? lmeg_release_get($id) : null;   // keep existing linked ids on edit

    $release_at = sanitize_text_field(wp_unslash($_POST['release_at'] ?? ''));
    $release_at = $release_at !== '' ? date('Y-m-d H:i:s', strtotime($release_at)) : null;

    $data = [
        'title'       => sanitize_text_field(wp_unslash($_POST['title'] ?? '')),
        'artwork_url' => esc_url_raw(wp_unslash($_POST['artwork_url'] ?? '')),
        'preview_url' => esc_url_raw(wp_unslash($_POST['preview_url'] ?? '')),
        'release_at'  => $release_at,
        'description' => sanitize_textarea_field(wp_unslash($_POST['description'] ?? '')),
        'links'       => sanitize_textarea_field(wp_unslash($_POST['links'] ?? '')),
        'formats'     => sanitize_textarea_field(wp_unslash($_POST['formats'] ?? '')),
        'status'      => in_array(($_POST['status'] ?? ''), ['draft', 'scheduled', 'released'], true) ? $_POST['status'] : 'draft',
        'updated_at'  => $now,
    ];
    $fmt = ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'];

    if ($id) {
        $wpdb->update($t, $data, ['id' => $id], $fmt, ['%d']);
    } else {
        $data['created_at'] = $now; $fmt[] = '%s';
        $wpdb->insert($t, $data, $fmt);
        $id = (int) $wpdb->insert_id;
    }

    // Build the working release object (new field values + existing linked ids).
    $rel = (object) array_merge((array) ($prev ?: []), $data, ['id' => $id]);

    // Cascade — create/sync the drop, the WP page and the shop product.
    $drop_id    = lmeg_release_sync_drop($rel);
    $rel->drop_id = $drop_id;
    $drop_slug  = $drop_id ? $wpdb->get_var($wpdb->prepare('SELECT slug FROM ' . lmeg_drops_table() . ' WHERE id = %d', $drop_id)) : '';
    $page_id    = lmeg_release_sync_page($rel, (string) $drop_slug);
    $product_id = lmeg_release_sync_product($rel);

    $wpdb->update($t,
        ['drop_id' => $drop_id ?: null, 'page_id' => $page_id ?: null, 'product_id' => $product_id ?: null],
        ['id' => $id], ['%d', '%d', '%d'], ['%d']);

    return $id;
}

/* -------------------------------------------------------------------------
 * Catalog import — build releases straight from an Apple Music discography.
 * Each imported release runs the same cascade (drop + page + product).
 * ---------------------------------------------------------------------- */

/** Insert one release from a plain data array and run the full cascade. */
function lmeg_release_create_from_import(array $f) {
    global $wpdb;
    $t   = lmeg_releases_table();
    // Duplicate barrier — never build a second release for the same Apple album
    // or the same title. Returns the existing id instead of creating a copy.
    $existing = lmeg_release_find_existing((int) ($f['apple_id'] ?? 0), (string) ($f['title'] ?? ''));
    if ($existing) return $existing;
    $now = current_time('mysql');
    $release_at = !empty($f['release_at']) ? date('Y-m-d H:i:s', strtotime($f['release_at'])) : null;

    $data = [
        'title'       => sanitize_text_field($f['title'] ?? ''),
        'artwork_url' => esc_url_raw($f['artwork_url'] ?? ''),
        'preview_url' => esc_url_raw($f['preview_url'] ?? ''),
        'apple_id'    => !empty($f['apple_id']) ? (int) $f['apple_id'] : null,
        'release_at'  => $release_at,
        'description' => sanitize_textarea_field($f['description'] ?? ''),
        'links'       => sanitize_textarea_field($f['links'] ?? ''),
        'formats'     => sanitize_textarea_field($f['formats'] ?? 'Digital'),
        'tracks'      => isset($f['tracks']) ? (string) $f['tracks'] : '',
        'status'      => in_array(($f['status'] ?? ''), ['draft', 'scheduled', 'released'], true) ? $f['status'] : 'released',
        'created_at'  => $now,
        'updated_at'  => $now,
    ];
    // Pull the full tracklist from Apple (song titles, durations, per-track 30s previews).
    if ($data['tracks'] === '' && !empty($data['apple_id']) && function_exists('lmeg_itunes_album_tracks')) {
        $tl = lmeg_itunes_album_tracks((int) $data['apple_id']);
        if ($tl) {
            $data['tracks'] = wp_json_encode($tl);
        }
    }
    // The cover clip comes from the release's own tracklist when there is one.
    $pick = (string) lmeg_release_preview_for((object) $data);
    if ($pick !== '') $data['preview_url'] = esc_url_raw($pick);
    $wpdb->insert($t, $data);
    $id = (int) $wpdb->insert_id;
    if (!$id) return 0;

    $rel = (object) array_merge($data, ['id' => $id]);
    $drop_id    = lmeg_release_sync_drop($rel);
    $rel->drop_id = $drop_id;
    $drop_slug  = $drop_id ? $wpdb->get_var($wpdb->prepare('SELECT slug FROM ' . lmeg_drops_table() . ' WHERE id = %d', $drop_id)) : '';
    $page_id    = lmeg_release_sync_page($rel, (string) $drop_slug);
    $product_id = lmeg_release_sync_product($rel);
    $wpdb->update($t,
        ['drop_id' => $drop_id ?: null, 'page_id' => $page_id ?: null, 'product_id' => $product_id ?: null],
        ['id' => $id], ['%d', '%d', '%d'], ['%d']);
    return $id;
}

/** Import the checked releases from the choose-stage form. Returns [created, skipped]. */
function lmeg_release_import_selected() {
    $artist = sanitize_text_field(wp_unslash($_POST['artist_name'] ?? ''));
    $rows   = json_decode(wp_unslash($_POST['releases_json'] ?? '[]'), true);
    $picked = array_map('intval', (array) ($_POST['pick'] ?? []));
    if (!is_array($rows) || !$picked) return [0, 0];

    $created = 0; $skipped = 0;
    foreach ($rows as $r) {
        $aid = (int) ($r['apple_id'] ?? 0);
        if (!in_array($aid, $picked, true)) continue;
        // Skip anything already in Fanloop — by Apple id OR title (barrier against
        // building a second copy when Apple returns a different edition id).
        if (lmeg_release_find_existing($aid, $r['clean_title'] ?? ($r['title'] ?? ''))) { $skipped++; continue; }

        // Streaming links (Spotify / Apple Music / Deezer) + best-effort preview.
        $links   = lmeg_release_streaming_links($r['clean_title'] ?? ($r['title'] ?? ''), $r['url'] ?? '', '');
        // The preview comes from the release's own Apple tracklist (create_from_import).
        // A search is only the fallback when there is no Apple id, and only a hit
        // by this artist with this title counts.
        $preview = '';
        if (!$aid && function_exists('lmeg_itunes_search')) {
            $want = strtolower(trim((string) ($r['clean_title'] ?? $r['title'] ?? '')));
            foreach ((array) lmeg_itunes_search(trim($artist . ' ' . $want), 5) as $hit) {
                if (stripos((string) $hit['artist'], $artist) !== false && strtolower(trim((string) $hit['title'])) === $want && !empty($hit['preview_url'])) { $preview = $hit['preview_url']; break; }
            }
        }
        lmeg_release_create_from_import([
            'title'       => $r['clean_title'] ?? ($r['title'] ?? ''),
            'artwork_url' => $r['artwork'] ?? '',
            'preview_url' => $preview,
            'apple_id'    => $aid,
            'release_at'  => $r['release_date'] ?? '',
            'links'       => $links,
            'formats'     => 'Digital',
            'status'      => 'released',
        ]);
        $created++;
    }
    return [$created, $skipped];
}

/** The import screen — search an artist, then pick releases to build. */
function lmeg_releases_render_import() {
    if (function_exists('lmeg_media_enqueue')) lmeg_media_enqueue();
    $term      = sanitize_text_field(wp_unslash($_POST['artist_term'] ?? ($_GET['term'] ?? '')));
    $artist_id = (int) ($_POST['artist_id'] ?? 0);
    $did_find  = (($_POST['lmeg_import_action'] ?? '') === 'find');
    ?>
    <p style="margin-top:6px;"><a href="<?php echo esc_url(admin_url('admin.php?page=lmeg-releases')); ?>">&larr; All releases</a></p>
    <form method="post" style="max-width:760px;background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px 18px;margin-bottom:18px;">
        <?php wp_nonce_field('lmeg_import', 'lmeg_import_nonce'); ?>
        <input type="hidden" name="lmeg_import_action" value="find">
        <label style="font-weight:600;display:block;margin-bottom:6px;">Import a catalog from Apple Music</label>
        <div style="display:flex;gap:8px;">
            <input type="text" name="artist_term" class="regular-text" value="<?php echo esc_attr($term); ?>" placeholder="Artist name, or paste an Apple Music artist link" style="flex:1;">
            <button class="button button-primary">Find releases</button>
        </div>
        <p class="description" style="margin-top:8px;">Pulls the artist&rsquo;s releases from Apple Music. Pick which to build &mdash; each becomes a <strong>release page</strong>, a <strong>drop</strong>, and a <strong>shop product</strong>, with artwork, date, a streaming link and a preview.</p>
    </form>
    <?php
    if (!$did_find || $term === '') return;

    // A pasted Apple Music link (or raw id) resolves the artist directly — no
    // name-guessing, no candidate list. Otherwise fall back to a name search.
    $link_id = (!$artist_id) ? lmeg_itunes_artist_id_from_input($term) : 0;
    if ($link_id) {
        $artist_id   = $link_id;
        $artists     = [];
        $artist_name = lmeg_itunes_artist_name($artist_id) ?: 'this artist';
    } else {
        $artists = function_exists('lmeg_itunes_artist_search') ? lmeg_itunes_artist_search($term, 6) : [];
        if (!$artists) { echo '<div class="notice notice-warning"><p>No artist found for &ldquo;' . esc_html($term) . '&rdquo;. Check the spelling, or paste their Apple Music artist link.</p></div>'; return; }
        if (!$artist_id) $artist_id = (int) $artists[0]['id'];
        $artist_name = $artists[0]['name'];
        foreach ($artists as $a) { if ((int) $a['id'] === $artist_id) $artist_name = $a['name']; }
    }

    if (count($artists) > 1) {
        echo '<form method="post" style="max-width:760px;margin-bottom:14px;">';
        wp_nonce_field('lmeg_import', 'lmeg_import_nonce');
        echo '<input type="hidden" name="lmeg_import_action" value="find"><input type="hidden" name="artist_term" value="' . esc_attr($term) . '">';
        echo '<div style="font-weight:600;margin-bottom:6px;">Which ' . esc_html($term) . '?</div><div style="display:flex;flex-wrap:wrap;gap:8px;">';
        foreach ($artists as $a) {
            $on = (int) $a['id'] === $artist_id;
            echo '<button name="artist_id" value="' . (int) $a['id'] . '" class="button' . ($on ? ' button-primary' : '') . '">' . esc_html($a['name']) . ' <span style="opacity:.6;">· ' . esc_html($a['genre']) . '</span></button>';
        }
        echo '</div></form>';
    }

    $releases = function_exists('lmeg_itunes_artist_releases') ? lmeg_itunes_artist_releases($artist_id) : [];
    if (!$releases) { echo '<div class="notice notice-warning"><p>No releases found for ' . esc_html($artist_name) . '.</p></div>'; return; }

    $new_count = 0;
    foreach ($releases as $r) { if (!lmeg_release_by_apple_id((int) $r['apple_id'])) $new_count++; }
    ?>
    <form method="post" id="lmeg-import-form" style="max-width:920px;">
        <?php wp_nonce_field('lmeg_import', 'lmeg_import_nonce'); ?>
        <input type="hidden" name="lmeg_import_action" value="import">
        <input type="hidden" name="artist_name" value="<?php echo esc_attr($artist_name); ?>">
        <input type="hidden" name="releases_json" value="<?php echo esc_attr(wp_json_encode($releases)); ?>">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin:2px 0 10px;">
            <strong><?php echo count($releases); ?> releases for <?php echo esc_html($artist_name); ?> &middot; <?php echo (int) $new_count; ?> new</strong>
            <button type="submit" class="button button-primary button-hero lmeg-build-btn">Build selected in Fanloop</button>
        </div>
        <p class="description" style="margin:0 0 12px;">Each release becomes a drop, a release page, a shop product and a tracklist &mdash; so a full catalog can take up to a minute to build. You&rsquo;ll get a confirmation and the new cards when it&rsquo;s done.</p>
        <table class="widefat striped">
            <thead><tr><th style="width:32px;"></th><th style="width:52px;"></th><th>Release</th><th>Type</th><th>Released</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($releases as $r) :
                $exists = lmeg_release_by_apple_id((int) $r['apple_id']);
                $art = $r['artwork'] ? '<img src="' . esc_url($r['artwork']) . '" style="width:40px;height:40px;border-radius:6px;object-fit:cover;display:block;border:1px solid #e5e7eb">' : ''; ?>
                <tr>
                    <td><?php echo $exists ? '' : '<input type="checkbox" name="pick[]" value="' . (int) $r['apple_id'] . '" checked>'; ?></td>
                    <td><?php echo $art; ?></td>
                    <td><strong><?php echo esc_html($r['clean_title']); ?></strong></td>
                    <td><?php echo esc_html($r['kind']); ?></td>
                    <td><?php echo esc_html($r['release_date']); ?></td>
                    <td><?php echo $exists ? '<span style="color:#15803d;font-weight:600;">✓ already built</span>' : '<span style="color:#6b7280;">new</span>'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p style="margin-top:12px;"><button type="submit" class="button button-primary button-hero lmeg-build-btn">Build selected in Fanloop</button></p>
        <p id="lmeg-build-status" role="status" aria-live="polite" style="display:none;margin-top:10px;padding:12px 14px;border-radius:10px;background:linear-gradient(160deg,#161826,#1C1F2E);border:1px solid rgba(255,255,255,.12);color:#F4F5F7;font-size:13.5px;"></p>
    </form>
    <script>
    (function(){
        var f = document.getElementById('lmeg-import-form');
        if (!f) return;
        f.addEventListener('submit', function(){
            var n = f.querySelectorAll('input[name="pick[]"]:checked').length;
            if (!n) return; // nothing chosen — let it submit as a no-op
            f.querySelectorAll('.lmeg-build-btn').forEach(function(b){
                b.disabled = true;
                b.textContent = '⏳ Building…';
                b.style.opacity = '.7';
            });
            var st = document.getElementById('lmeg-build-status');
            if (st) {
                st.style.display = 'block';
                st.innerHTML = '⏳ Building <strong>' + n + '</strong> release' + (n === 1 ? '' : 's') +
                    ' — creating a drop, release page, shop product and tracklist for each. This can take up to a minute; keep this tab open. The page will refresh with your new releases when it&rsquo;s done.';
            }
        });
    })();
    </script>
    <?php
}

/** A unique slug within $table, keeping $keep_id's own slug free. */
function lmeg_release_unique_slug($table, $base, $keep_id = 0) {
    global $wpdb;
    $base = sanitize_title($base) ?: 'release';
    $slug = $base; $i = 2;
    while ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE slug = %s AND id <> %d", $slug, (int) $keep_id))) {
        $slug = $base . '-' . $i++;
    }
    return $slug;
}

/** Create or update the release's Drop (countdown + notify + release-day broadcast). */
function lmeg_release_sync_drop($rel) {
    global $wpdb;
    $t       = lmeg_drops_table();
    $drop_id = (int) ($rel->drop_id ?? 0);
    if ($drop_id && !$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE id = %d", $drop_id))) $drop_id = 0;

    $slug = $drop_id
        ? ($wpdb->get_var($wpdb->prepare("SELECT slug FROM $t WHERE id = %d", $drop_id)) ?: lmeg_release_unique_slug($t, $rel->title, $drop_id))
        : lmeg_release_unique_slug($t, $rel->title);

    $links  = function_exists('lmeg_drop_parse_links') ? lmeg_drop_parse_links($rel->links) : [];
    $status = ($rel->status === 'draft') ? 'draft' : 'scheduled';

    $notify_tag_id = null;
    if (function_exists('lmeg_get_or_create_tag')) {
        $tag = lmeg_get_or_create_tag('drop:' . $slug, 'Drop: ' . $rel->title, true, '#d05fa2');
        if ($tag) $notify_tag_id = (int) $tag->id;
    }

    $data = [
        'title'         => (string) $rel->title,
        'slug'          => $slug,
        'cover_url'     => ($rel->artwork_url ?: null),
        'description'   => ($rel->description ?: null),
        'release_at'    => ($rel->release_at ?: null),
        'links'         => wp_json_encode($links),
        'notify_tag_id' => $notify_tag_id,
        'audience'      => 'notify',
        'status'        => $status,
    ];
    if ($drop_id) {
        $wpdb->update($t, $data, ['id' => $drop_id]);
    } else {
        $data['notify_count'] = 0;
        $data['created_at']   = current_time('mysql');
        $wpdb->insert($t, $data);
        $drop_id = (int) $wpdb->insert_id;
    }
    return $drop_id;
}

/** Create or update the real WP release page that embeds the drop block. */
function lmeg_release_sync_page($rel, $drop_slug) {
    $content = $drop_slug !== '' ? '[fanloop_drop slug="' . $drop_slug . '"]' : '[fanloop_drop]';
    $status  = ($rel->status === 'draft') ? 'draft' : 'publish';
    $page_id = (int) ($rel->page_id ?? 0);

    $postarr = [
        'post_title'   => ($rel->title ?: 'Release'),
        'post_name'    => lmeg_release_page_slug(($rel->title ?: 'Release'), (int) $page_id),
        'post_content' => $content,
        'post_type'    => 'page',
        'post_status'  => $status,
    ];
    if ($page_id && function_exists('get_post') && get_post($page_id)) {
        $postarr['ID'] = $page_id;
        wp_update_post($postarr);
    } else {
        $page_id = (int) wp_insert_post($postarr);
    }
    // Full-width Elementor template so the drop renders full-bleed.
    $tpl = lmeg_release_page_template();
    if ($page_id && $tpl !== '') update_post_meta($page_id, '_wp_page_template', $tpl);
    return $page_id;
}

/** Create or update the single shop product whose variants are the formats. */
function lmeg_release_sync_product($rel) {
    global $wpdb;
    $t = $wpdb->prefix . 'lmeg_products';
    $product_id = (int) ($rel->product_id ?? 0);
    if ($product_id && !$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE id = %d", $product_id))) $product_id = 0;

    // Formats (one per line) → the product's comma-separated variants field.
    $formats  = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($rel->formats ?? ''))));
    $variants = implode(', ', $formats);

    $slug = $product_id
        ? ($wpdb->get_var($wpdb->prepare("SELECT slug FROM $t WHERE id = %d", $product_id)) ?: lmeg_release_unique_slug($t, $rel->title, $product_id))
        : lmeg_release_unique_slug($t, $rel->title);

    // Sellable only once released; a future release date becomes a pre-order.
    $status    = ($rel->status === 'released') ? 'active' : 'draft';
    $preorder  = (!empty($rel->release_at) && strtotime($rel->release_at) > time()) ? $rel->release_at : null;

    $data = [
        'title'       => (string) $rel->title,
        'slug'        => $slug,
        'description' => ($rel->description ?: null),
        'cover_url'   => ($rel->artwork_url ?: null),
        'preview_url' => (string) lmeg_release_preview_for($rel),
        'variants'    => ($variants ?: null),
        'preorder_at' => $preorder,
        'status'      => $status,
    ];
    if ($product_id) {
        $wpdb->update($t, $data, ['id' => $product_id]);
    } else {
        $data['currency']   = 'USD';
        $data['type']       = 'digital';
        $data['processor']  = 'stripe';
        $data['created_at'] = current_time('mysql');
        $wpdb->insert($t, $data);
        $product_id = (int) $wpdb->insert_id;
    }
    return $product_id;
}

/** The releases list (or an empty state that explains the one-form idea). */
function lmeg_releases_render_list() {
    $rows = lmeg_releases_all();
    if (empty($rows)) {
        echo '<div style="max-width:640px;margin-top:8px;background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:22px 24px;">'
           . '<h2 style="margin-top:2px;">Plan a release in one place</h2>'
           . '<p style="font-size:14px;color:#3c434a;line-height:1.6;">A release here becomes your <strong>drop</strong> (countdown + &ldquo;notify me&rdquo; + the release-day broadcast), a <strong>release page</strong> on your site, and a <strong>shop product</strong> with format options (Digital, CD, Vinyl&hellip;) &mdash; all from one form, kept in sync when you edit.</p>'
           . '<p style="margin-top:16px;"><a href="' . esc_url(admin_url('admin.php?page=lmeg-releases&action=new')) . '" class="button button-primary button-hero">Create your first release</a></p>'
           . '</div>';
        return;
    }
    // Short label for a streaming service chip.
    $short_label = function ($l) {
        $map = ['Apple Music' => 'Apple', 'YouTube Music' => 'YouTube', 'Amazon Music' => 'Amazon'];
        return $map[$l] ?? $l;
    };

    echo '<div class="lmeg-rel-cards">';
    foreach ($rows as $r) {
        $edit_url = admin_url('admin.php?page=lmeg-releases&edit=' . (int) $r->id);
        $when = $r->release_at ? date_i18n('M j, Y', strtotime($r->release_at)) : '—';

        // Parse "Label | URL" streaming links.
        $links = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $r->links) as $ln) {
            if (strpos($ln, '|') !== false) {
                list($l, $u) = array_map('trim', explode('|', $ln, 2));
                if ($l !== '' && $u !== '') $links[] = [$l, $u];
            }
        }
        $formats = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $r->formats)));
        $clicks  = (!empty($r->drop_id) && function_exists('lmeg_link_clicks_total')) ? (int) lmeg_link_clicks_total((int) $r->drop_id) : 0;

        // Where the "open" icon points: the live release page, else the drop share URL.
        $open_url = '';
        if (!empty($r->page_id) && get_post_status((int) $r->page_id)) $open_url = get_permalink((int) $r->page_id);
        if (!$open_url && !empty($r->drop_id) && function_exists('lmeg_drop_get')) {
            $d = lmeg_drop_get((int) $r->drop_id);
            if ($d && !empty($d->slug)) $open_url = home_url('/?drop=' . rawurlencode($d->slug));
        }

        echo '<div class="lmeg-rel-card">';
        // Cover
        if ($r->artwork_url) {
            echo '<a href="' . esc_url($edit_url) . '" class="lmeg-rel-card__cover"><img src="' . esc_url($r->artwork_url) . '" alt="' . esc_attr($r->title) . '" loading="lazy"></a>';
        } else {
            echo '<a href="' . esc_url($edit_url) . '" class="lmeg-rel-card__cover lmeg-rel-card__cover--empty"></a>';
        }
        echo '<div class="lmeg-rel-card__body">';
        echo '<div class="lmeg-rel-card__top">' . lmeg_release_status_pill($r->status) . '<span>' . esc_html($when) . '</span></div>';
        echo '<a class="lmeg-rel-card__title" href="' . esc_url($edit_url) . '">' . esc_html($r->title ?: '(untitled)') . '</a>';

        // Stats
        echo '<div class="lmeg-rel-card__stats">'
           . '<span title="Streaming-link clicks"><strong>' . number_format_i18n($clicks) . '</strong> ' . _n('click', 'clicks', $clicks, 'lmeg') . '</span>'
           . '<span><strong>' . count($links) . '</strong> ' . _n('link', 'links', count($links), 'lmeg') . '</span>'
           . '<span><strong>' . count($formats) . '</strong> ' . _n('format', 'formats', count($formats), 'lmeg') . '</span>'
           . '</div>';

        // Streaming link chips (open each service directly)
        if ($links) {
            echo '<div class="lmeg-rel-card__links">';
            foreach ($links as $lk) {
                echo '<a class="lmeg-rel-chip" href="' . esc_url($lk[1]) . '" target="_blank" rel="noopener">' . esc_html($short_label($lk[0])) . '</a>';
            }
            echo '</div>';
        }

        // Footer: edit + open-links icon
        echo '<div class="lmeg-rel-card__foot">';
        echo '<a href="' . esc_url($edit_url) . '" class="button button-small">Edit</a>';
        if ($open_url) {
            echo '<a href="' . esc_url($open_url) . '" target="_blank" rel="noopener" class="lmeg-rel-open" title="Open the release page &amp; links">'
               . lmeg_icon('send', ['size' => 15, 'sw' => 2]) . '</a>';
        }
        echo '</div>';

        echo '</div></div>';
    }
    echo '</div>';

    // Card styling (inline — Autoptimize serves a cached admin.css).
    echo '<style>
    .lmeg-admin .lmeg-rel-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:16px;margin-top:16px;}
    .lmeg-admin .lmeg-rel-card{background:linear-gradient(160deg,#161826,#1C1F2E);border:1px solid rgba(255,255,255,.08);border-radius:14px;overflow:hidden;display:flex;flex-direction:column;transition:transform .12s ease,border-color .12s ease;}
    .lmeg-admin .lmeg-rel-card:hover{transform:translateY(-2px);border-color:rgba(255,255,255,.18);}
    .lmeg-admin .lmeg-rel-card__cover{display:block;aspect-ratio:1/1;background:#0E0F16;}
    .lmeg-admin .lmeg-rel-card__cover img{width:100%;height:100%;object-fit:cover;display:block;}
    .lmeg-admin .lmeg-rel-card__cover--empty{background:linear-gradient(135deg,#1C1F2E,#12141F);}
    .lmeg-admin .lmeg-rel-card__body{padding:12px 14px;display:flex;flex-direction:column;gap:8px;flex:1;}
    .lmeg-admin .lmeg-rel-card__top{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:11.5px;color:#8B90A0;}
    .lmeg-admin .lmeg-rel-card__title{font-size:15px;font-weight:700;color:#F4F5F7!important;line-height:1.25;text-decoration:none!important;}
    .lmeg-admin .lmeg-rel-card__title:hover{color:#E58BBD!important;}
    .lmeg-admin .lmeg-rel-card__stats{display:flex;gap:14px;font-size:12px;color:#8B90A0;}
    .lmeg-admin .lmeg-rel-card__stats strong{color:#F4F5F7;font-variant-numeric:tabular-nums;}
    .lmeg-admin .lmeg-rel-card__links{display:flex;flex-wrap:wrap;gap:6px;}
    .lmeg-admin .lmeg-rel-chip{display:inline-flex;align-items:center;padding:3px 10px;border-radius:999px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.12);color:#F4F5F7!important;font-size:11.5px;font-weight:500;text-decoration:none!important;}
    .lmeg-admin .lmeg-rel-chip:hover{background:rgba(208,95,162,.25);border-color:rgba(208,95,162,.5);}
    .lmeg-admin .lmeg-rel-card__foot{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:auto;padding-top:6px;}
    .lmeg-admin .lmeg-rel-open{display:inline-flex;align-items:center;justify-content:center;width:32px;height:30px;border-radius:8px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.12);color:#F4F5F7!important;}
    .lmeg-admin .lmeg-rel-open:hover{background:var(--lmegA-accent,#D05FA2);border-color:var(--lmegA-accent,#D05FA2);}
    </style>';
}

/** Streaming-link click analytics for one release (totals + IPs). */
/* ---------------------------------------------------------------------------
 * Demo release — ?demo=1 on the Releases page shows a sample single with a
 * fully populated analytics panel (same shapes the link-tracking helpers
 * return), so the layout can be shown before a real drop exists. Deterministic,
 * never written. Mirrors the Fans/Audience/Insights demo previews.
 * ------------------------------------------------------------------------- */
function lmeg_release_demo_release() {
    $released = strtotime(current_time('Y-m-d')) - 19 * 86400;
    return (object) [
        'id' => 0, 'title' => 'Blue Hour', 'artwork_url' => '', 'preview_url' => '', 'apple_id' => '',
        'release_at' => date('Y-m-d 00:00:00', $released),
        'description' => 'Late-summer single — the first taste of the next record.',
        'links' => wp_json_encode(['Spotify' => 'https://open.spotify.com/', 'Apple Music' => 'https://music.apple.com/', 'YouTube' => 'https://www.youtube.com/', 'Deezer' => 'https://www.deezer.com/', 'Bandcamp' => 'https://bandcamp.com/']),
        'formats' => "Digital\nVinyl", 'tracks' => '', 'status' => 'published', 'drop_id' => 0, 'product_id' => 0, 'page_id' => 0,
    ];
}

/** Synthetic click analytics in the exact shapes lmeg_link_clicks_* return. */
function lmeg_release_demo_analytics() {
    $seed = 7;
    $rnd = function ($lo, $hi) use (&$seed) { $seed = ($seed * 1103515245 + 12345) % 2147483648; return $lo + ($seed / 2147483648) * ($hi - $lo); };
    $today = strtotime(current_time('Y-m-d'));
    // 30 days, oldest→newest: pre-release trickle, release-day spike (19 days
    // ago), decay, a second bump when the email went out (9 days ago).
    $daily = [];
    for ($i = 29; $i >= 0; $i--) {
        $d = date('Y-m-d', $today - $i * 86400);
        if ($i > 19)      $v = $rnd(4, 14);
        elseif ($i == 19) $v = 214;
        elseif ($i == 9)  $v = 126;
        elseif ($i == 8)  $v = 88;
        else              $v = 120 * pow(0.78, 19 - $i) + $rnd(12, 26) + ($i == 7 ? 20 : 0);
        $daily[$d] = (int) round($v);
    }
    $total = array_sum($daily);
    $split = function ($shares) use ($total) { $out = []; $acc = 0; $keys = array_keys($shares); foreach ($keys as $k => $key) { $n = ($k === count($keys) - 1) ? $total - $acc : (int) round($total * $shares[$key]); $acc += $n; $out[$key] = $n; } return $out; };
    $bySvc = $split(['Spotify' => .54, 'Apple Music' => .23, 'YouTube' => .12, 'Bandcamp' => .07, 'Deezer' => .04]);
    $by = []; foreach ($bySvc as $label => $n) $by[] = ['label' => $label, 'clicks' => $n, 'last' => date('Y-m-d H:i:s', $today - (int) $rnd(600, 86400))];
    $sources = $split(['instagram.com' => .41, '(direct)' => .27, 'facebook.com' => .12, 'tiktok.com' => .09, 'google.com' => .06, 'x.com' => .05]);
    $geoN = $split(['US' => .46, 'CA' => .21, 'GB' => .11, 'DE' => .06, 'AU' => .05, 'FR' => .04, 'NL' => .04, 'BR' => .03]);
    $geo = []; foreach ($geoN as $cc => $n) $geo[] = ['cc' => $cc, 'n' => $n];
    $labels = array_keys($bySvc); $ccs = array_keys($geoN);
    $fans = ['maya.k@example.com', 'j.ortiz@example.com', '', '', 'sam.lee@example.com', '', 'priya@example.com', '', '', 'theo.b@example.com', '', ''];
    $recent = [];
    for ($k = 0; $k < 12; $k++) {
        $recent[] = (object) [
            'id' => 0, 'drop_id' => 0, 'release_id' => 0, 'label' => $labels[(int) $rnd(0, 4.99)], 'target_url' => '', 'subscriber_id' => 0,
            'ip' => '203.0.113.' . (int) $rnd(2, 250), 'country' => $ccs[(int) $rnd(0, 7.99)], 'user_agent' => '', 'referrer' => '',
            'created_at' => date('Y-m-d H:i:s', $today + 86400 - (int) $rnd(900, 3 * 86400)), 'fan_label' => $fans[$k],
        ];
    }
    usort($recent, function ($a, $b) { return strcmp($b->created_at, $a->created_at); });
    return [
        'stats'   => ['total' => $total, 'unique' => (int) round($total * 0.71), 'known' => (int) round($total * 0.18)],
        'by' => $by, 'sources' => $sources, 'recent' => $recent, 'daily' => $daily, 'geo' => $geo,
    ];
}

/** The demo view: banner + sample release header + the analytics panel in demo mode. */
function lmeg_releases_render_demo() {
    $rel = lmeg_release_demo_release();
    $links = (array) json_decode((string) $rel->links, true);
    $card = 'background:linear-gradient(160deg,#161826,#1C1F2E);border:1px solid rgba(255,255,255,.09);border-radius:14px;color:#F4F5F7;';
    if (function_exists('lmeg_demo_banner')) echo lmeg_demo_banner('lmeg-releases');
    ?>
    <p style="margin-top:6px;"><a href="<?php echo esc_url(admin_url('admin.php?page=lmeg-releases')); ?>">&larr; All releases</a></p>
    <div style="<?php echo $card; ?>max-width:900px;padding:16px 18px;margin-bottom:18px;display:flex;gap:16px;align-items:center;flex-wrap:wrap;font-family:var(--lmegA-font,-apple-system,'Segoe UI',Roboto,sans-serif);">
        <div style="width:84px;height:84px;border-radius:14px;background:linear-gradient(135deg,#7C6CF6,#D05FA2);flex:0 0 auto;box-shadow:0 6px 20px rgba(0,0,0,.4);" aria-hidden="true"></div>
        <div style="flex:1 1 260px;min-width:220px;">
            <div style="font:800 24px/1.1 var(--lmegA-font,inherit);"><?php echo esc_html($rel->title); ?> <span style="font-size:12px;font-weight:600;color:#34D399;background:rgba(52,211,153,.12);border:1px solid rgba(52,211,153,.35);border-radius:20px;padding:2px 9px;vertical-align:middle;margin-left:6px;">Sample</span></div>
            <div style="margin-top:6px;font-size:13px;color:#C9CCD6;">Single · released <?php echo esc_html(date_i18n('M j, Y', strtotime($rel->release_at))); ?> · <?php echo esc_html($rel->description); ?></div>
            <div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;">
                <?php foreach ($links as $label => $url) : ?>
                    <span style="font-size:11px;font-weight:700;color:#F4F5F7;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.16);border-radius:999px;padding:4px 10px;"><?php echo esc_html($label); ?></span>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php
    lmeg_release_render_clicks_panel($rel, true);
}

function lmeg_release_render_clicks_panel($rel, $demo = false) {
    global $wpdb;
    $drop_id = (int) $rel->drop_id;
    if ($demo) {
        // Sample analytics — same shapes as the helpers below, nothing read.
        $D = lmeg_release_demo_analytics();
        $stats = $D['stats']; $by = $D['by']; $sources = $D['sources']; $recent = $D['recent']; $daily = $D['daily']; $geo = $D['geo'];
    } else {
        $stats   = lmeg_link_clicks_stats($drop_id);
        $by      = lmeg_link_clicks_by_label($drop_id);
        $sources = lmeg_link_clicks_by_source($drop_id, 6);
        $recent  = lmeg_link_clicks_recent($drop_id, 12);
        $daily   = lmeg_link_clicks_daily($drop_id, 30);
        $geo     = function_exists('lmeg_link_clicks_by_country') ? lmeg_link_clicks_by_country($drop_id, 8) : [];
    }
    $total   = (int) $stats['total'];

    // Brand colour per streaming service (for the bars + dots).
    $svc = function ($label) {
        $l = strtolower((string) $label);
        if (strpos($l, 'spotify') !== false)    return '#1DB954';
        if (strpos($l, 'apple') !== false)      return '#FC3C44';
        if (strpos($l, 'youtube') !== false)    return '#FF0000';
        if (strpos($l, 'deezer') !== false)     return '#A238FF';
        if (strpos($l, 'amazon') !== false)     return '#00A8E1';
        if (strpos($l, 'tidal') !== false)      return '#38E5FF';
        if (strpos($l, 'bandcamp') !== false)   return '#629AA9';
        if (strpos($l, 'soundcloud') !== false) return '#FF5500';
        return '#7C6CF6';
    };
    $card = 'background:linear-gradient(160deg,#161826,#1C1F2E);border:1px solid rgba(255,255,255,.09);border-radius:14px;';
    $lbl  = 'font:600 11px/1 var(--lmegA-font,inherit);letter-spacing:.06em;text-transform:uppercase;color:#8B90A0;';
    $top_service = !empty($by) ? $by[0] : null;
    $max_svc = 0; foreach ($by as $b) $max_svc = max($max_svc, (int) $b['clicks']);
    $max_src = $sources ? max($sources) : 0;
    // Geo: separate the known-country rows from the Unknown bucket for display.
    $geo_known = array_values(array_filter($geo, function ($g) { return $g['cc'] !== ''; }));
    $geo_max   = 0; foreach ($geo_known as $g) $geo_max = max($geo_max, (int) $g['n']);
    $top_country = !empty($geo_known) ? $geo_known[0]['cc'] : '';
    $top_country_name = $top_country && function_exists('lmeg_country_by_iso') && ($cc = lmeg_country_by_iso($top_country)) ? $cc[1] : $top_country;
    $geo_countries = count($geo_known);
    ?>
    <div class="lmeg-la" style="max-width:900px;margin-bottom:18px;color:#F4F5F7;font-family:var(--lmegA-font,-apple-system,'Segoe UI',Roboto,sans-serif);">
        <div style="display:flex;align-items:baseline;justify-content:space-between;gap:10px;margin-bottom:10px;">
            <strong style="font-size:15px;color:#F4F5F7;">Release analytics</strong>
            <span style="<?php echo $lbl; ?>">Streaming-link clicks · with IP<?php if (!$demo && !empty($rel->id)): ?> · <a href="<?php echo esc_url(admin_url('admin.php?page=lmeg-releases&edit=' . (int) $rel->id . '&demo=1')); ?>" style="color:#E58BBD;text-transform:none;letter-spacing:0;">preview with demo data</a><?php endif; ?></span>
        </div>
        <?php if (!$total): ?>
            <div style="<?php echo $card; ?>padding:22px;color:#8B90A0;">No clicks yet — this fills in as fans tap the links on the release page.<?php if (!$demo && !empty($rel->id)): ?> <a href="<?php echo esc_url(admin_url('admin.php?page=lmeg-releases&edit=' . (int) $rel->id . '&demo=1')); ?>" style="color:#E58BBD;">Preview with demo data →</a><?php endif; ?></div>
        <?php else: ?>
            <!-- KPI tiles -->
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:12px;">
                <div style="<?php echo $card; ?>padding:14px 16px;">
                    <div style="font:800 28px/1 var(--lmegA-font,inherit);color:#F4F5F7;font-variant-numeric:tabular-nums;"><?php echo number_format_i18n($total); ?></div>
                    <div style="<?php echo $lbl; ?>margin-top:6px;">Total clicks</div>
                </div>
                <div style="<?php echo $card; ?>padding:14px 16px;">
                    <div style="font:800 28px/1 var(--lmegA-font,inherit);color:#F4F5F7;font-variant-numeric:tabular-nums;"><?php echo number_format_i18n((int) $stats['unique']); ?></div>
                    <div style="<?php echo $lbl; ?>margin-top:6px;">Unique visitors</div>
                </div>
                <div style="<?php echo $card; ?>padding:14px 16px;">
                    <div style="font:800 28px/1 var(--lmegA-font,inherit);color:#34D399;font-variant-numeric:tabular-nums;"><?php echo number_format_i18n((int) $stats['known']); ?></div>
                    <div style="<?php echo $lbl; ?>margin-top:6px;">Known fans</div>
                </div>
                <div style="<?php echo $card; ?>padding:14px 16px;">
                    <div style="font:800 18px/1.1 var(--lmegA-font,inherit);color:<?php echo esc_attr($top_service ? $svc($top_service['label']) : '#F4F5F7'); ?>;"><?php echo esc_html($top_service ? ($top_service['label'] ?: '—') : '—'); ?></div>
                    <div style="<?php echo $lbl; ?>margin-top:8px;">Top destination</div>
                </div>
                <?php if ($top_country): ?>
                <div style="<?php echo $card; ?>padding:14px 16px;">
                    <div style="font:800 18px/1.1 var(--lmegA-font,inherit);color:#F4F5F7;"><?php echo esc_html(trim(lmeg_flag_emoji($top_country) . ' ' . $top_country_name)); ?></div>
                    <div style="<?php echo $lbl; ?>margin-top:8px;">Top location<?php echo $geo_countries > 1 ? ' · ' . (int) $geo_countries . ' countries' : ''; ?></div>
                </div>
                <?php endif; ?>
            </div>
            <!-- clicks over time -->
            <div style="<?php echo $card; ?>padding:14px 16px;margin-bottom:12px;">
                <div style="<?php echo $lbl; ?>margin-bottom:6px;">Clicks · last 30 days</div>
                <?php
                echo lmeg_chart_line(array_values($daily), [
                    'color'  => '#7C6CF6',
                    'uid'    => 'rel-clicks-' . $drop_id,
                    'h'      => 66,
                    'labels' => array_map(function ($d) { return date_i18n('M j', strtotime($d)); }, array_keys($daily)),
                    'suffix' => ' clicks',
                ]);
                ?>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px;">
                <!-- by destination service -->
                <div style="<?php echo $card; ?>padding:14px 16px;">
                    <div style="<?php echo $lbl; ?>margin-bottom:10px;">By destination</div>
                    <?php foreach ($by as $b): $c = (int) $b['clicks']; $w = $max_svc ? max(4, round(100 * $c / $max_svc)) : 0; $pct = $total ? round(100 * $c / $total) : 0; ?>
                        <div style="display:flex;align-items:center;gap:9px;margin:7px 0;">
                            <span style="flex:0 0 8px;width:8px;height:8px;border-radius:50%;background:<?php echo esc_attr($svc($b['label'])); ?>;"></span>
                            <span style="flex:0 0 96px;font-size:13px;color:#F4F5F7;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo esc_html($b['label'] ?: '(link)'); ?></span>
                            <span style="flex:1;height:8px;background:rgba(255,255,255,.07);border-radius:5px;overflow:hidden;"><span style="display:block;height:100%;width:<?php echo $w; ?>%;background:<?php echo esc_attr($svc($b['label'])); ?>;border-radius:5px;"></span></span>
                            <span style="flex:0 0 auto;font-size:12.5px;color:#F4F5F7;font-variant-numeric:tabular-nums;"><?php echo number_format_i18n($c); ?></span>
                            <span style="flex:0 0 40px;text-align:right;font-size:11.5px;color:#8B90A0;"><?php echo $pct; ?>%</span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <!-- top sources -->
                <div style="<?php echo $card; ?>padding:14px 16px;">
                    <div style="<?php echo $lbl; ?>margin-bottom:10px;">Where clicks came from</div>
                    <?php if (!$sources): ?>
                        <p style="color:#8B90A0;font-size:13px;margin:0;">No referrer data yet.</p>
                    <?php else: foreach ($sources as $host => $c): $w = $max_src ? max(4, round(100 * $c / $max_src)) : 0; ?>
                        <div style="display:flex;align-items:center;gap:9px;margin:7px 0;">
                            <span style="flex:0 0 120px;font-size:13px;color:#F4F5F7;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo esc_html($host); ?></span>
                            <span style="flex:1;height:8px;background:rgba(255,255,255,.07);border-radius:5px;overflow:hidden;"><span style="display:block;height:100%;width:<?php echo $w; ?>%;background:#7C6CF6;border-radius:5px;"></span></span>
                            <span style="flex:0 0 auto;font-size:12.5px;color:#F4F5F7;font-variant-numeric:tabular-nums;"><?php echo number_format_i18n($c); ?></span>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
                <!-- top locations -->
                <div style="<?php echo $card; ?>padding:14px 16px;">
                    <div style="<?php echo $lbl; ?>margin-bottom:10px;">Top locations</div>
                    <?php if (empty($geo_known)): ?>
                        <p style="color:#8B90A0;font-size:13px;margin:0;">Mapping clicks to countries — check back shortly.</p>
                    <?php else: foreach ($geo_known as $g):
                        $cc = $g['cc']; $c = (int) $g['n'];
                        $name = (function_exists('lmeg_country_by_iso') && ($row = lmeg_country_by_iso($cc))) ? $row[1] : $cc;
                        $w = $geo_max ? max(4, round(100 * $c / $geo_max)) : 0;
                        $pct = $total ? round(100 * $c / $total) : 0; ?>
                        <div style="display:flex;align-items:center;gap:9px;margin:7px 0;">
                            <span style="flex:0 0 auto;font-size:15px;"><?php echo esc_html(lmeg_flag_emoji($cc) ?: '🏳'); ?></span>
                            <span style="flex:0 0 118px;font-size:13px;color:#F4F5F7;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo esc_html($name); ?></span>
                            <span style="flex:1;height:8px;background:rgba(255,255,255,.07);border-radius:5px;overflow:hidden;"><span style="display:block;height:100%;width:<?php echo $w; ?>%;background:#34D399;border-radius:5px;"></span></span>
                            <span style="flex:0 0 auto;font-size:12.5px;color:#F4F5F7;font-variant-numeric:tabular-nums;"><?php echo number_format_i18n($c); ?></span>
                            <span style="flex:0 0 40px;text-align:right;font-size:11.5px;color:#8B90A0;"><?php echo $pct; ?>%</span>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>
            <!-- recent clicks -->
            <details style="margin-top:12px;">
                <summary style="cursor:pointer;color:#E58BBD;font-size:13px;">Recent clicks (with IP)</summary>
                <div style="<?php echo $card; ?>padding:6px 14px 10px;margin-top:8px;">
                <table style="width:100%;border-collapse:collapse;">
                    <?php $th = 'text-align:left;padding:7px 8px;border-bottom:1px solid rgba(255,255,255,.12);color:#8B90A0;font-size:11px;text-transform:uppercase;letter-spacing:.05em;';
                          $td = 'padding:7px 8px;border-bottom:1px solid rgba(255,255,255,.06);color:#F4F5F7;font-size:13px;'; ?>
                    <thead><tr><th style="<?php echo $th; ?>">When</th><th style="<?php echo $th; ?>">Destination</th><th style="<?php echo $th; ?>">IP</th><th style="<?php echo $th; ?>">Fan</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $cl):
                        $fan = '';
                        if (!empty($cl->fan_label)) {
                            $fan = (string) $cl->fan_label;   // demo rows carry the label inline
                        } elseif ((int) $cl->subscriber_id) {
                            $sub = defined('LMEG_TABLE') ? $wpdb->get_row($wpdb->prepare(
                                "SELECT * FROM {$wpdb->prefix}" . LMEG_TABLE . " WHERE id = %d", (int) $cl->subscriber_id
                            )) : null;
                            $fan = $sub ? ($sub->email ?: ($sub->name ?? ('#' . (int) $cl->subscriber_id))) : ('#' . (int) $cl->subscriber_id);
                        } ?>
                        <tr>
                            <td style="<?php echo $td; ?>white-space:nowrap;"><?php echo esc_html(date_i18n('M j, g:i a', strtotime($cl->created_at))); ?></td>
                            <td style="<?php echo $td; ?>"><span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:<?php echo esc_attr($svc($cl->label)); ?>;margin-right:6px;"></span><?php echo esc_html($cl->label ?: '(link)'); ?></td>
                            <td style="<?php echo $td; ?>font-family:monospace;"><?php $fl = !empty($cl->country) ? lmeg_flag_emoji($cl->country) : ''; echo ($fl ? '<span style="font-family:initial;margin-right:5px;">' . esc_html($fl) . '</span>' : '') . esc_html($cl->ip ?: '—'); ?></td>
                            <td style="<?php echo $td; ?>"><?php echo $fan ? esc_html($fan) : '<span style="color:#8B90A0;">anon</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </details>
        <?php endif; ?>
    </div>
    <?php
}

/** The create / edit form (the record itself; cascade wiring lands next slice). */
function lmeg_releases_render_form($edit = null, $demo = false) {
    if (function_exists('lmeg_media_enqueue')) lmeg_media_enqueue();
    $r = $edit ?: (object) ['id' => 0, 'title' => '', 'artwork_url' => '', 'preview_url' => '', 'release_at' => null, 'description' => '', 'links' => '', 'formats' => "Digital\nCD\nVinyl", 'status' => 'draft'];
    $release_local = $r->release_at ? date('Y-m-d\TH:i', strtotime($r->release_at)) : '';
    if ($demo && $edit && function_exists('lmeg_demo_banner')) {
        // Banner links back to THIS release's live view, not the list.
        echo str_replace(admin_url('admin.php?page=lmeg-releases'), admin_url('admin.php?page=lmeg-releases&edit=' . (int) $edit->id), lmeg_demo_banner('lmeg-releases'));
    }
    ?>
    <p style="margin-top:6px;"><a href="<?php echo esc_url(admin_url('admin.php?page=lmeg-releases')); ?>">&larr; All releases</a></p>
    <?php if ($edit) :
        // Identity card — artwork, title, when, and the public page URL (with a
        // one-tap copy) — so the release is recognisable before the form + panels.
        $pub  = function_exists('lmeg_release_public_url') ? (string) lmeg_release_public_url($edit) : '';
        $when = $edit->release_at ? date_i18n('M j, Y', strtotime($edit->release_at)) : '';
        $st   = ucfirst((string) ($edit->status ?: 'draft'));
        $stc  = ($edit->status === 'published') ? '#1f9d63' : (($edit->status === 'scheduled') ? '#7C6CF6' : '#646970'); ?>
        <div style="max-width:720px;background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px 16px;margin-bottom:16px;display:flex;gap:14px;align-items:center;">
            <?php if (!empty($edit->artwork_url)) : ?>
                <img src="<?php echo esc_url($edit->artwork_url); ?>" alt="" width="72" height="72" style="width:72px;height:72px;border-radius:10px;object-fit:cover;flex:0 0 auto;box-shadow:0 2px 8px rgba(0,0,0,.18);">
            <?php else : ?>
                <div style="width:72px;height:72px;border-radius:10px;background:linear-gradient(135deg,#7C6CF6,#D05FA2);flex:0 0 auto;" aria-hidden="true"></div>
            <?php endif; ?>
            <div style="min-width:0;flex:1 1 auto;">
                <div style="font-size:17px;font-weight:700;color:#1d2327;line-height:1.2;"><?php echo esc_html($edit->title); ?></div>
                <div style="margin-top:4px;font-size:12px;color:#1d2327;"><span style="display:inline-block;padding:1px 8px;border-radius:20px;background:<?php echo $stc; ?>;color:#fff;font-weight:600;font-size:11px;"><?php echo esc_html($st); ?></span><?php if ($when) : ?> <span style="margin-left:6px;">Released <?php echo esc_html($when); ?></span><?php endif; ?></div>
                <?php if ($pub) : ?>
                <div style="margin-top:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <a href="<?php echo esc_url($pub); ?>" target="_blank" rel="noopener" style="font-size:13px;word-break:break-all;"><?php echo esc_html($pub); ?></a>
                    <button type="button" class="button button-small" onclick="var a=this.previousElementSibling,b=this;if(navigator.clipboard){navigator.clipboard.writeText(a.href).then(function(){b.textContent='Copied';setTimeout(function(){b.textContent='Copy link';},1500);});}">Copy link</button>
                </div>
                <?php else : ?>
                <div style="margin-top:8px;font-size:12px;color:#1d2327;">No public page yet — it’s created when the release is saved.</div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <?php $linked = $edit ? lmeg_release_linked($edit) : []; if ($linked): ?>
        <div style="max-width:720px;background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:12px 16px;margin-bottom:16px;">
            <strong style="display:block;margin-bottom:8px;">Connected pieces</strong>
            <div style="display:flex;flex-wrap:wrap;gap:18px;">
                <?php foreach ($linked as $p): ?>
                    <div>
                        <span style="font-weight:600;"><?php echo esc_html($p['label']); ?></span>
                        <span style="margin-left:6px;">
                            <?php if (!empty($p['view'])): ?><a href="<?php echo esc_url($p['view']); ?>" target="_blank" rel="noopener">View</a><?php endif; ?>
                            <?php if (!empty($p['view']) && !empty($p['edit'])): ?><span style="color:#c7cbd1;"> | </span><?php endif; ?>
                            <?php if (!empty($p['edit'])): ?><a href="<?php echo esc_url($p['edit']); ?>">Edit</a><?php endif; ?>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($edit && ($demo || !empty($edit->drop_id)) && function_exists('lmeg_link_clicks_total')): lmeg_release_render_clicks_panel($edit, (bool) $demo); endif; ?>
    <form method="post" style="max-width:720px;">
        <?php wp_nonce_field('lmeg_release_save', 'lmeg_release_nonce'); ?>
        <input type="hidden" name="lmeg_release_action" value="save">
        <input type="hidden" name="release_id" value="<?php echo (int) $r->id; ?>">
        <table class="form-table" role="presentation">
            <tr><th><label for="r_title">Title</label></th><td>
                <input name="title" id="r_title" class="regular-text" required value="<?php echo esc_attr($r->title); ?>" placeholder="New single — &ldquo;Moonchild&rdquo;">
            </td></tr>
            <tr><th>Artwork</th><td>
                <?php echo lmeg_image_field('artwork_url', $r->artwork_url, ['title' => 'Choose release artwork', 'hint' => 'Square cover art. Pick from your Media Library.']); ?>
            </td></tr>
            <tr><th><label for="r_release">Release date &amp; time</label></th><td>
                <input type="datetime-local" name="release_at" id="r_release" value="<?php echo esc_attr($release_local); ?>">
                <p class="description">Site timezone. The drop countdown runs to this moment.</p>
            </td></tr>
            <tr><th><label for="r_desc">Description</label></th><td>
                <textarea name="description" id="r_desc" rows="3" class="large-text" placeholder="A one-line tease for the release."><?php echo esc_textarea($r->description); ?></textarea>
            </td></tr>
            <tr><th><label for="r_preview_url">Audio preview</label></th><td>
                <input type="url" name="preview_url" id="r_preview_url" class="regular-text" value="<?php echo esc_attr($r->preview_url ?? ''); ?>" placeholder="https://… 30-second clip (.m4a / .mp3)">
                <?php echo lmeg_preview_finder_html($r->title, 'preview_url'); ?>
                <p class="description">A 30-second clip fans can play on the release page &mdash; and it auto-fills the same preview on the shop product. <strong>Find preview</strong> pulls the official Apple Music clip; or paste your own URL.</p>
            </td></tr>
            <tr><th><label for="r_links">Streaming links</label></th><td>
                <textarea name="links" id="r_links" rows="6" class="large-text code" placeholder="Spotify | https://open.spotify.com/…&#10;Apple Music | https://music.apple.com/…&#10;Bandcamp | https://…&#10;Merch | https://…&#10;Watch the video | https://…"><?php echo esc_textarea($r->links); ?></textarea>
                <p class="description">One per line, <code>Label | URL</code> &mdash; shown as buttons on the release page after release, in this order.
                Add <strong>any</strong> extra links you like (Bandcamp, SoundCloud, merch, tour, a video&hellip;); they&rsquo;re kept exactly as typed.
                <br>&ldquo;Refresh streaming links&rdquo; only <em>fills in gaps</em> for Spotify / Apple Music / YouTube / Deezer &mdash; it never touches or removes your custom lines.
                <br>Every button is click-tracked (with visitor IP) through <code>/lc/&hellip;</code>; totals show below and on each release.</p>
            </td></tr>
            <tr><th><label for="r_formats">Formats</label></th><td>
                <textarea name="formats" id="r_formats" rows="3" class="large-text" placeholder="Digital&#10;CD&#10;Vinyl"><?php echo esc_textarea($r->formats); ?></textarea>
                <p class="description">One per line. These become the buyer&rsquo;s format options on the shop product.</p>
            </td></tr>
            <tr><th><label for="r_status">Status</label></th><td>
                <select name="status" id="r_status">
                    <?php foreach (['draft' => 'Draft', 'scheduled' => 'Scheduled', 'released' => 'Released'] as $k => $v): ?>
                        <option value="<?php echo esc_attr($k); ?>" <?php selected($r->status, $k); ?>><?php echo esc_html($v); ?></option>
                    <?php endforeach; ?>
                </select>
            </td></tr>
        </table>
        <p>
            <button class="button button-primary button-hero">Save release</button>
            <span class="description" style="margin-left:10px;">Next: saving will also create the drop, the release page, and the shop product.</span>
        </p>
    </form>
    <?php
}
