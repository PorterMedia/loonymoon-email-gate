<?php
/**
 * Fan app settings — what the team can change in the app without a developer.
 *
 * Fanloop › App settings holds the app's photos (Home hero cut-out and its
 * backdrop, the show-page photo) and the landmark stages list. The app reads
 * them from GET /fanloop/v1/config on launch; anything left empty falls back
 * to the photo bundled in the app, and landmarks fall back to the theme's
 * 'fanloop_app_landmarks' filter.
 */

if (!defined('ABSPATH')) exit;

define('LMEG_APP_SETTINGS_OPT', 'lmeg_app_settings');

/** Image slots: key => [label, help]. */
function lmeg_app_settings_images() {
    return [
        'hero_cutout'   => ['Home hero: band cut-out', 'A PNG with a transparent background, about 1000 px tall. It fades in over the backdrop.'],
        'hero_backdrop' => ['Home hero: backdrop', 'A dark photo or texture behind the cut-out. JPG, about 1200 px wide.'],
        'show_photo'    => ['Show pages: photo', 'The photo at the top of every show page. JPG, about 2000 px wide.'],
    ];
}

function lmeg_app_settings() {
    $s = get_option(LMEG_APP_SETTINGS_OPT, []);
    return is_array($s) ? $s : [];
}

/** Landmark stages from settings ("Title | URL" per line), or null when the team hasn't set any. */
function lmeg_app_settings_landmarks() {
    $raw = trim((string) (lmeg_app_settings()['landmarks'] ?? ''));
    if ($raw === '') return null;
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $bits  = array_map('trim', explode('|', $line, 2));
        $url   = isset($bits[1]) && preg_match('#^https?://#i', $bits[1]) ? $bits[1] : '';
        $out[] = ['title' => $bits[0], 'url' => $url];
    }
    return $out;
}

add_action('rest_api_init', function () {
    register_rest_route('fanloop/v1', '/config', [
        'methods' => 'GET', 'callback' => 'lmeg_app_rest_config', 'permission_callback' => '__return_true',
    ]);
});

function lmeg_app_rest_config() {
    $s   = lmeg_app_settings();
    $out = ['artist' => function_exists('lmeg_artist') ? lmeg_artist() : get_bloginfo('name')];
    foreach (array_keys(lmeg_app_settings_images()) as $k) {
        $out[$k] = !empty($s[$k]) ? esc_url_raw($s[$k]) : null; // null → the app uses its bundled photo
    }
    $res = rest_ensure_response($out);
    $res->header('Cache-Control', 'no-cache, max-age=0');
    return $res;
}

/* ---------------------------------------------------------------------------
 * Admin — Fanloop › App settings
 * ------------------------------------------------------------------------- */

add_action('admin_menu', function () {
    $hook = add_submenu_page('lmeg', 'App settings', 'App settings', 'manage_options', 'lmeg-app-settings', 'lmeg_app_settings_page');
    add_action('admin_print_scripts-' . $hook, 'wp_enqueue_media');
}, 29);

function lmeg_app_settings_page() {
    if (!current_user_can('manage_options')) return;
    $notice = '';
    if (($_POST['lmeg_app_settings_action'] ?? '') === 'save' && check_admin_referer('lmeg_app_settings', 'lmeg_app_settings_nonce')) {
        $s = lmeg_app_settings();
        foreach (array_keys(lmeg_app_settings_images()) as $k) {
            $s[$k] = esc_url_raw(trim(wp_unslash($_POST[$k] ?? '')));
        }
        $s['landmarks'] = sanitize_textarea_field(wp_unslash($_POST['landmarks'] ?? ''));
        update_option(LMEG_APP_SETTINGS_OPT, $s, false);
        $notice = '<div class="notice notice-success"><p>Saved. Fans see it the next time they open the app.</p></div>';
    }
    $s = lmeg_app_settings();

    // Show the current list (from the theme) until the team saves their own.
    $landmarks = (string) ($s['landmarks'] ?? '');
    if (trim($landmarks) === '') {
        $lines = [];
        foreach ((array) apply_filters('fanloop_app_landmarks', []) as $l) {
            $l = (array) $l;
            $t = (string) ($l['title'] ?? $l[0] ?? '');
            if ($t !== '') $lines[] = $t . ' | ' . (string) ($l['url'] ?? $l[1] ?? '');
        }
        $landmarks = implode("\n", $lines);
    }
    ?>
    <div class="wrap">
        <h1>App settings</h1>
        <p style="max-width:720px;">Photos and lists in the fan app that change without an app update. Leave a photo empty to use the one built into the app. Releases, tour dates and early listening have their own Fanloop screens.</p>
        <?php echo $notice; ?>
        <form method="post">
            <?php wp_nonce_field('lmeg_app_settings', 'lmeg_app_settings_nonce'); ?>
            <input type="hidden" name="lmeg_app_settings_action" value="save">
            <table class="form-table" role="presentation">
            <?php foreach (lmeg_app_settings_images() as $k => $meta) : $val = (string) ($s[$k] ?? ''); ?>
                <tr><th scope="row"><?php echo esc_html($meta[0]); ?></th><td>
                    <div class="lmeg-app-img" data-key="<?php echo esc_attr($k); ?>">
                        <img src="<?php echo esc_url($val); ?>" alt="" style="max-width:220px;max-height:160px;display:<?php echo $val ? 'block' : 'none'; ?>;margin-bottom:8px;background:#111;border-radius:8px;">
                        <input type="hidden" name="<?php echo esc_attr($k); ?>" value="<?php echo esc_attr($val); ?>">
                        <button type="button" class="button lmeg-app-img-pick"><?php echo $val ? 'Change photo' : 'Choose photo'; ?></button>
                        <button type="button" class="button-link lmeg-app-img-clear" style="margin-left:8px;display:<?php echo $val ? 'inline' : 'none'; ?>;">Use the built-in photo</button>
                        <p class="description"><?php echo esc_html($meta[1]); ?><?php echo $val ? '' : ' Using the built-in photo.'; ?></p>
                    </div>
                </td></tr>
            <?php endforeach; ?>
                <tr><th scope="row"><label for="lmeg-app-landmarks">Landmark stages</label></th><td>
                    <textarea id="lmeg-app-landmarks" name="landmarks" rows="10" class="large-text code"><?php echo esc_textarea($landmarks); ?></textarea>
                    <p class="description">Shown under Shows. One per line: <code>Name · City | https://video-link</code>. The link is optional.</p>
                </td></tr>
            </table>
            <?php submit_button('Save app settings'); ?>
        </form>
    </div>
    <script>
    (function () {
        document.querySelectorAll('.lmeg-app-img').forEach(function (box) {
            var input = box.querySelector('input'), img = box.querySelector('img');
            var pick = box.querySelector('.lmeg-app-img-pick'), clear = box.querySelector('.lmeg-app-img-clear');
            var frame;
            pick.addEventListener('click', function () {
                if (!frame) {
                    frame = wp.media({ title: 'Choose a photo for the app', button: { text: 'Use this photo' }, library: { type: 'image' }, multiple: false });
                    frame.on('select', function () {
                        var a = frame.state().get('selection').first().toJSON();
                        input.value = a.url; img.src = a.url; img.style.display = 'block';
                        clear.style.display = 'inline'; pick.textContent = 'Change photo';
                    });
                }
                frame.open();
            });
            clear.addEventListener('click', function () {
                input.value = ''; img.style.display = 'none'; clear.style.display = 'none'; pick.textContent = 'Choose photo';
            });
        });
    })();
    </script>
    <?php
}
