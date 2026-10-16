<?php
/**
 * Optional admin branding and a matching toolbar for logged-in frontend visitors.
 */
defined('ABSPATH') || exit;

add_action('admin_head-plugin-editor.php', function () {
    global $plugins;

    if (is_array($plugins)) {
        unset($plugins[plugin_basename(MOZZY_ASSISTANCE_DIR.'mozzy-assistance.php')]);
    }
});

add_action('admin_init', function () {
    if (mozzy_assistance_branding_enabled()) {
        remove_all_actions('admin_color_scheme_picker');
    }
}, 999);

function mozzy_assistance_branding_bypass()
{
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only request flags change styling only; Elementor validates its own requests.
    // Elementor owns its editor shell, preview iframe and AJAX responses. Do not
    // inject admin/toolbar styles, TinyMCE overrides or session UI into them.
    $action = $_REQUEST['action'] ?? '';
    if (is_string($action) && ($action === 'elementor' || strpos($action, 'elementor_') === 0)) return true;
    $preview = $_GET['elementor-preview'] ?? null;
    if ((is_string($preview) || is_int($preview)) && ctype_digit((string) $preview) && (int) $preview > 0) return true;

    return is_admin() && mozzy_assistance_access_allowed('branding') && isset($_GET['mozzy_admin_theme'])
        && is_string($_GET['mozzy_admin_theme']) && sanitize_text_field(wp_unslash($_GET['mozzy_admin_theme'])) === 'off';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
}

function mozzy_assistance_hide_legacy_admin_design()
{
    $settings = mozzy_assistance_branding_settings();
    return mozzy_assistance_license_module_allowed('branding') && get_stylesheet() === '121creative-SouthernGulfNRM'
        && ($settings['enabled'] === 'yes' || $settings['appearance_when_off'] === 'wordpress');
}

// Suppress only the known design assets; other theme hooks and public styles remain.
add_action('init', function () {
    if (mozzy_assistance_hide_legacy_admin_design()) {
        remove_action('admin_enqueue_scripts', 'admin_style');
    }
}, 20);

add_action('admin_enqueue_scripts', function () {
    if (! mozzy_assistance_hide_legacy_admin_design()) {
        return;
    }
    wp_dequeue_style('121creative-admin-icons');
    wp_dequeue_style('121creative-admin');
    wp_dequeue_script('121creative-admin-navigation');
    wp_dequeue_script('121creative-admin-actions');
}, 999);

function mozzy_assistance_workspace_branding_url()
{
    $connection = (array) get_option('mozzy_assistance_settings', []);
    if (empty($connection['token'])) return '';
    $sync = (array) get_option('mozzy_assistance_branding_sync', []);
    foreach ([$connection['project_url'] ?? '', $sync['project_url'] ?? ''] as $project_url) {
        if (! is_string($project_url)) continue;
        $parts = wp_parse_url($project_url);
        // Pairing and heartbeat responses carry the canonical owner/workspace dashboard URL.
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || ! preg_match('#^/([a-z0-9]+(?:-[a-z0-9]+)*)/([a-z0-9]+(?:-[a-z0-9]+)*)/?$#', $parts['path'] ?? '', $matches)) continue;
        $origin = 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        return $origin.'/'.$matches[1].'/'.$matches[2].'/workspace/agency-branding';
    }
    return '';
}

function mozzy_assistance_branding_settings()
{
    $saved = (array) get_option('mozzy_assistance_branding', []);
    $settings = wp_parse_args($saved, [
        'enabled' => 'no',
        'appearance_when_off' => 'wordpress',
        'icon_style' => $saved ? 'twentytwo' : 'material',
        'logo_light_id' => isset($saved['logo_id']) ? $saved['logo_id'] : 0,
        'logo_dark_id' => 0,
        'agency_favicon_id' => 0,
        'primary' => '#064b67',
        'secondary' => '#086484',
        'mode' => 'light',
        'login_background' => 'dots',
        'login_business_name' => '',
        'login_headline' => '',
        'login_intro' => '',
        'login_services' => '',
        'login_address' => '',
        'login_street_address' => '',
        'login_street_type' => '',
        'login_suburb' => '',
        'login_postcode' => '',
        'login_state' => '',
        'login_address_verified' => '',
        'login_phone' => '',
        'login_email' => '',
        'login_website' => '',
    ]);

    $settings['enabled'] = $settings['enabled'] === 'yes' ? 'yes' : 'no';
    $settings['appearance_when_off'] = 'wordpress';
    $settings['icon_style'] = in_array($settings['icon_style'], ['material', 'lucide', 'phosphor', 'twentytwo', 'wordpress'], true) ? $settings['icon_style'] : ($saved ? 'twentytwo' : 'material');
    $settings['logo_light_id'] = absint($settings['logo_light_id']);
    $settings['logo_dark_id'] = absint($settings['logo_dark_id']);
    $settings['agency_favicon_id'] = absint($settings['agency_favicon_id']);
    $settings['mode'] = $settings['mode'] === 'dark' ? 'dark' : 'light';
    $settings['login_background'] = in_array($settings['login_background'], ['dots', 'aurora', 'mesh', 'contours', 'spotlight'], true) ? $settings['login_background'] : 'dots';
    foreach (['login_business_name', 'login_headline', 'login_phone'] as $key) {
        $settings[$key] = is_string($settings[$key]) ? sanitize_text_field($settings[$key]) : '';
    }
    $settings['login_intro'] = is_string($settings['login_intro']) ? sanitize_textarea_field($settings['login_intro']) : '';
    $settings['login_services'] = mozzy_assistance_branding_services($settings['login_services']);
    $settings['login_address'] = is_string($settings['login_address']) ? sanitize_textarea_field($settings['login_address']) : '';
    $parts = array_intersect_key($settings, array_flip(['login_street_address', 'login_street_type', 'login_suburb', 'login_postcode', 'login_state']));
    if (! array_key_exists('login_street_address', $saved)) {
        $parts = mozzy_assistance_branding_parse_address($settings['login_address']);
    }
    $parts = mozzy_assistance_branding_clean_address($parts);
    $settings = array_merge($settings, $parts);
    $settings['login_address'] = mozzy_assistance_branding_format_address($parts);
    $settings['login_address_verified'] = is_string($settings['login_address_verified']) && $settings['login_address_verified'] === $settings['login_address'] ? $settings['login_address_verified'] : '';
    $settings['login_email'] = is_string($settings['login_email']) ? sanitize_email($settings['login_email']) : '';
    $settings['login_website'] = is_string($settings['login_website']) ? esc_url_raw($settings['login_website'], ['http', 'https']) : '';
    foreach (['primary' => '#064b67', 'secondary' => '#086484'] as $key => $default) {
        $color = is_string($settings[$key]) ? sanitize_hex_color($settings[$key]) : false;
        if ($color && strlen($color) === 4) {
            $color = '#'.$color[1].$color[1].$color[2].$color[2].$color[3].$color[3];
        }
        $settings[$key] = $color ?: $default;
    }

    return $settings;
}

/** Apply only fields published by Geckada. A completed version is acknowledged on the next heartbeat. */
function mozzy_assistance_branding_apply_control_response($response)
{
    if (! mozzy_assistance_response_ok($response) || ! mozzy_assistance_license_module_allowed('branding')) return;
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $control = is_array($body) ? ($body['branding_control'] ?? null) : null;
    if (is_array($control) && isset($control['enabled']) && $control['enabled'] === false) {
        delete_option('mozzy_assistance_branding_sync');
        return;
    }
    if (! is_array($control) || ! isset($control['version'], $control['fields']) || ! is_array($control['fields'])) return;
    $version = absint($control['version']);
    $sync = (array) get_option('mozzy_assistance_branding_sync', []);
    if (! $version || $version <= (int) ($sync['version'] ?? 0)
        || $version < (int) ($sync['attempted_version'] ?? 0)) return;
    if ($version > (int) ($sync['attempted_version'] ?? 0)) {
        $sync['attempted_version'] = $version;
        update_option('mozzy_assistance_branding_sync', $sync, false);
    }
    $managed = ['enabled', 'primary', 'secondary', 'mode', 'login_background', 'login_business_name', 'login_headline', 'login_intro', 'login_services', 'login_street_address', 'login_street_type', 'login_suburb', 'login_postcode', 'login_state', 'login_phone', 'login_email', 'login_website', 'logo_light', 'logo_dark', 'agency_favicon'];
    $overrides = isset($control['overrides']) && is_array($control['overrides']) ? array_intersect($control['overrides'], $managed) : [];
    $fields = array_intersect_key($control['fields'], array_flip($managed));
    $settings = (array) get_option('mozzy_assistance_branding', []);
    $next = $settings;
    foreach ($fields as $key => $value) {
        if (in_array($key, $overrides, true)) continue;
        if (in_array($key, ['logo_light', 'logo_dark', 'agency_favicon'], true)) {
            $id_key = $key === 'agency_favicon' ? 'agency_favicon_id' : $key.'_id';
            if ($value === null) { $next[$id_key] = 0; continue; }
            $attachment = mozzy_assistance_branding_sync_asset($value);
            if (is_wp_error($attachment)) {
                update_option('mozzy_assistance_branding_sync', ['version' => (int) ($sync['version'] ?? 0), 'attempted_version' => $version, 'error' => $attachment->get_error_message()], false);
                return;
            }
            $next[$id_key] = $attachment;
            continue;
        }
        if (! is_string($value)) continue;
        if (in_array($key, ['primary', 'secondary'], true)) $value = sanitize_hex_color($value) ?: ($next[$key] ?? '#064b67');
        elseif ($key === 'enabled') $value = $value === 'yes' ? 'yes' : 'no';
        elseif ($key === 'mode') $value = $value === 'dark' ? 'dark' : 'light';
        elseif ($key === 'login_background') $value = in_array($value, ['dots', 'aurora', 'mesh', 'contours', 'spotlight'], true) ? $value : 'dots';
        elseif ($key === 'login_email') $value = sanitize_email($value);
        elseif ($key === 'login_website') $value = esc_url_raw($value, ['http', 'https']);
        elseif (in_array($key, ['login_intro', 'login_services'], true)) $value = sanitize_textarea_field($value);
        else $value = sanitize_text_field($value);
        $next[$key] = $value;
    }
    $parts = mozzy_assistance_branding_clean_address($next);
    $next['login_address'] = mozzy_assistance_branding_format_address($parts);
    $next['login_address_verified'] = '';
    $latest_sync = (array) get_option('mozzy_assistance_branding_sync', []);
    if ($version < (int) ($latest_sync['attempted_version'] ?? 0)
        || $version <= (int) ($latest_sync['version'] ?? 0)) return;
    update_option('mozzy_assistance_branding', $next, false);
    update_option('mozzy_assistance_branding_sync', [
        'version' => $version,
        'error' => '',
        'managed_by' => sanitize_text_field((string) ($control['managed_by'] ?? 'Agency')),
        'project_url' => esc_url_raw((string) ($control['project_url'] ?? ''), ['http', 'https']),
        'synced_at' => current_time('mysql', true),
        'managed_fields' => array_values(array_diff(array_keys($fields), $overrides)),
    ], false);
}

function mozzy_assistance_branding_sync_asset($asset)
{
    if (! is_array($asset) || ! isset($asset['url'], $asset['sha256'], $asset['mime'])
        || ! preg_match('/^[a-f0-9]{64}$/', $asset['sha256'])
        || ! in_array($asset['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) return new WP_Error('mozzy_branding_asset', 'Invalid branding image metadata.');
    $mozzy_origin = wp_parse_url(MOZZY_ASSISTANCE_ENDPOINT);
    $asset_origin = wp_parse_url($asset['url']);
    if (! is_array($asset_origin) || ! is_array($mozzy_origin)
        || ($mozzy_origin['scheme'] ?? '') !== ($asset_origin['scheme'] ?? '')
        || ($mozzy_origin['host'] ?? '') !== ($asset_origin['host'] ?? '')
        || ($mozzy_origin['port'] ?? null) !== ($asset_origin['port'] ?? null)) return new WP_Error('mozzy_branding_asset', 'Branding image origin is invalid.');
    $existing = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => '_mozzy_branding_sha256', 'meta_value' => $asset['sha256'], 'posts_per_page' => 1, 'fields' => 'ids']);
    if ($existing && wp_attachment_is_image($existing[0])) return (int) $existing[0];
    $settings = mozzy_assistance_settings();
    $response = wp_remote_get($asset['url'], ['headers' => ['Authorization' => 'Bearer '.$settings['token']], 'timeout' => 20, 'limit_response_size' => 2097153]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return new WP_Error('mozzy_branding_asset', 'Could not download a branding image.');
    $bytes = wp_remote_retrieve_body($response);
    if (strlen($bytes) > 2097152 || hash('sha256', $bytes) !== $asset['sha256']) return new WP_Error('mozzy_branding_asset', 'Branding image checksum or size is invalid.');
    $image = @getimagesizefromstring($bytes);
    if (! $image || $image['mime'] !== $asset['mime'] || $image[0] > 3000 || $image[1] > 3000) return new WP_Error('mozzy_branding_asset', 'Branding image format or dimensions are invalid.');
    $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$asset['mime']];
    $upload = wp_upload_bits('mozzy-agency-'.substr($asset['sha256'], 0, 16).'.'.$extension, null, $bytes);
    if (! empty($upload['error'])) return new WP_Error('mozzy_branding_asset', 'Could not save a branding image.');
    $id = wp_insert_attachment(['post_mime_type' => $asset['mime'], 'post_title' => 'Geckada agency branding', 'post_status' => 'inherit'], $upload['file']);
    if (is_wp_error($id)) return $id;
    require_once ABSPATH.'wp-admin/includes/image.php';
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $upload['file']));
    update_post_meta($id, '_mozzy_branding_sha256', $asset['sha256']);
    return $id;
}

function mozzy_assistance_branding_street_types()
{
    return ['Street', 'Road', 'Avenue', 'Drive', 'Court', 'Crescent', 'Place', 'Lane', 'Terrace', 'Parade', 'Highway', 'Boulevard', 'Way', 'Close', 'Circuit', 'Esplanade', 'Square', 'Walk', 'Alley', 'Track', 'Trail', 'Grove', 'Promenade', 'Strand'];
}

function mozzy_assistance_branding_states()
{
    return ['ACT' => 'Australian Capital Territory', 'NSW' => 'New South Wales', 'NT' => 'Northern Territory', 'QLD' => 'Queensland', 'SA' => 'South Australia', 'TAS' => 'Tasmania', 'VIC' => 'Victoria', 'WA' => 'Western Australia'];
}

function mozzy_assistance_branding_parse_address($address)
{
    $parts = ['login_street_address' => $address, 'login_street_type' => '', 'login_suburb' => '', 'login_postcode' => '', 'login_state' => ''];
    $address = trim(preg_replace('/\s+/', ' ', $address));
    if (preg_match('/^(.*?)\s*,\s*(.*?)\s+(ACT|NSW|NT|QLD|SA|TAS|VIC|WA)\s+(\d{4})(?:\s*,?\s*Australia)?$/i', $address, $match)) {
        $parts['login_street_address'] = trim($match[1]);
        $parts['login_suburb'] = trim($match[2]);
        $parts['login_state'] = strtoupper($match[3]);
        $parts['login_postcode'] = $match[4];
        foreach (mozzy_assistance_branding_street_types() as $type) {
            if (preg_match('/^(.*?)\s+'.preg_quote($type, '/').'$/i', $parts['login_street_address'], $street)) {
                $parts['login_street_address'] = trim($street[1]);
                $parts['login_street_type'] = $type;
                break;
            }
        }
    }
    return $parts;
}

function mozzy_assistance_branding_clean_address($parts)
{
    $clean = [];
    foreach (['login_street_address', 'login_street_type', 'login_suburb', 'login_postcode', 'login_state'] as $key) {
        $clean[$key] = isset($parts[$key]) && is_string($parts[$key]) ? trim(sanitize_text_field($parts[$key])) : '';
    }
    if (! in_array($clean['login_street_type'], mozzy_assistance_branding_street_types(), true)) {
        $clean['login_street_type'] = '';
    }
    if (! array_key_exists($clean['login_state'], mozzy_assistance_branding_states())) {
        $clean['login_state'] = '';
    }
    if (! preg_match('/^\d{4}$/', $clean['login_postcode'])) {
        $clean['login_postcode'] = '';
    }
    return $clean;
}

function mozzy_assistance_branding_format_address($parts, $for_maps = false)
{
    $street = trim($parts['login_street_address'].' '.$parts['login_street_type']);
    if ($for_maps) {
        $street = preg_replace('/^[A-Za-z0-9-]+\/(?=\d)/', '', $street);
    }
    $locality = trim(implode(' ', array_filter([$parts['login_suburb'], $parts['login_state'], $parts['login_postcode']], 'strlen')));
    $address = implode(', ', array_filter([$street, $locality], 'strlen'));
    return $for_maps && $address && $parts['login_state'] ? $address.', Australia' : $address;
}

function mozzy_assistance_branding_services($value)
{
    if (! is_string($value)) {
        return '';
    }

    $lines = preg_split('/\r\n|\r|\n/', $value);
    $services = array_filter(array_map('sanitize_text_field', $lines ?: []), 'strlen');

    return implode("\n", array_slice($services, 0, 12));
}

function mozzy_assistance_branding_enabled()
{
    $settings = mozzy_assistance_branding_settings();

    return mozzy_assistance_license_module_allowed('branding') && $settings['enabled'] === 'yes' && ! mozzy_assistance_branding_bypass();
}

add_filter('get_site_icon_url', function ($url, $size, $blog_id) {
    if (! mozzy_assistance_branding_enabled() || (! doing_action('admin_head') && ! doing_action('login_head'))
        || ($blog_id && (int) $blog_id !== get_current_blog_id())) {
        return $url;
    }

    $favicon_id = mozzy_assistance_branding_settings()['agency_favicon_id'];
    if (! $favicon_id || ! wp_attachment_is_image($favicon_id)) {
        return $url;
    }

    $favicon_url = wp_get_attachment_image_url($favicon_id, [$size, $size]);

    return $favicon_url ?: $url;
}, 10, 3);

add_filter('admin_body_class', function ($classes) {
    if (! mozzy_assistance_branding_enabled()) {
        return $classes;
    }

    $dark = mozzy_assistance_branding_settings()['mode'] === 'dark' ? ' mozzy-toolbar-profile-dark' : '';

    return $classes.' mozzy-admin-theme mozzy-icons-'.mozzy_assistance_branding_settings()['icon_style'].$dark.' ';
});

// Classic posts and pages render their editable document in a separate TinyMCE
// iframe, so the admin stylesheet cannot colour the writing surface directly.
add_filter('tiny_mce_before_init', function ($init) {
    if (! is_admin() || ! mozzy_assistance_branding_enabled() || mozzy_assistance_branding_settings()['mode'] !== 'dark') {
        return $init;
    }

    $init['content_style'] = ($init['content_style'] ?? '').'html,body#tinymce.mce-content-body{background:#242424!important;color:#ededed!important;}body#tinymce.mce-content-body a{color:#c9b7ff!important;}body#tinymce.mce-content-body hr,body#tinymce.mce-content-body table,body#tinymce.mce-content-body td,body#tinymce.mce-content-body th{border-color:#555!important;}';

    return $init;
});

add_filter('body_class', function ($classes) {
    if (mozzy_assistance_branding_enabled() && is_admin_bar_showing()) {
        $classes[] = 'mozzy-frontend-admin-bar';
        $classes[] = 'mozzy-icons-'.mozzy_assistance_branding_settings()['icon_style'];
        if (mozzy_assistance_branding_settings()['mode'] === 'dark') {
            $classes[] = 'mozzy-toolbar-profile-dark';
        }
    }

    return $classes;
});

add_filter('login_body_class', function ($classes) {
    if (! mozzy_assistance_branding_enabled()) {
        return $classes;
    }

    $settings = mozzy_assistance_branding_settings();
    $classes[] = 'mozzy-login-theme';
    if (empty($GLOBALS['interim_login'])) {
        $classes[] = 'mozzy-login-background-'.$settings['login_background'];
    }
    if ($settings['mode'] === 'dark') {
        $classes[] = 'mozzy-login-dark';
        if (! mozzy_assistance_branding_logo_url($settings['logo_dark_id']) && mozzy_assistance_branding_logo_url($settings['logo_light_id'])) {
            $classes[] = 'mozzy-login-fallback-logo';
        }
    }
    if (empty($GLOBALS['interim_login'])) {
        $classes[] = 'mozzy-login-centered';
    }
    if (($GLOBALS['action'] ?? '') === 'login' && isset($_GET['loggedout']) && is_string($_GET['loggedout'])
        && sanitize_text_field(wp_unslash($_GET['loggedout'])) === 'true') {
        $classes[] = 'mozzy-login-logged-out';
    }
    if (mozzy_assistance_branding_logo_url($settings['logo_'.$settings['mode'].'_id'])
        || mozzy_assistance_branding_logo_url($settings['logo_light_id'])) {
        $classes[] = 'mozzy-login-has-logo';
    }

    return $classes;
});

function mozzy_assistance_branding_icon_allowed_html()
{
    return [
        'svg' => array_fill_keys(['class', 'viewbox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'aria-hidden', 'focusable'], true),
        'path' => ['d' => true],
        'rect' => array_fill_keys(['x', 'y', 'width', 'height', 'rx'], true),
        'circle' => array_fill_keys(['cx', 'cy', 'r'], true),
    ];
}

function mozzy_assistance_branding_login_icon($name)
{
    $shapes = [
        'services' => '<path d="m12 2 1.8 6.2L20 10l-6.2 1.8L12 18l-1.8-6.2L4 10l6.2-1.8L12 2Z"/><path d="m19 17 .6 1.4L21 19l-1.4.6L19 21l-.6-1.4L17 19l1.4-.6L19 17Z"/>',
        'team' => '<path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5 8 8 0 0 1-3-.6L4 20l1.6-4.5A7.5 7.5 0 1 1 20 11.5Z"/><path d="M8.5 11.5h8"/>',
        'phone' => '<path d="M6.5 3.5 9 6l-1.5 2.2a15 15 0 0 0 6.3 6.3L16 13l2.5 2.5-1.1 3a2 2 0 0 1-2.1 1.3A17 17 0 0 1 4.2 8.7a2 2 0 0 1 1.3-2.1l1-3.1Z"/>',
        'email' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/>',
        'visit' => '<path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 1 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/>',
        'website' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.3 2.5 3.5 5.5 3.5 9s-1.2 6.5-3.5 9c-2.3-2.5-3.5-5.5-3.5-9S9.7 5.5 12 3Z"/>',
        'back' => '<path d="m11 5-7 7 7 7M4 12h16"/>',
    ];

    if (! isset($shapes[$name])) {
        return '';
    }

    return '<svg class="mozzy-login-icon mozzy-login-icon-'.$name.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.$shapes[$name].'</svg>';
}

add_action('login_footer', function () {
    if (! mozzy_assistance_branding_enabled() || ! empty($GLOBALS['interim_login'])) {
        return;
    }

    $settings = mozzy_assistance_branding_settings();
    ?>
    <div class="mozzy-login-background-live mozzy-login-background-<?php echo esc_attr($settings['login_background']); ?>" aria-hidden="true"></div>
    <?php
}, 5);

add_action('login_footer', function () {
    if (! mozzy_assistance_branding_enabled() || ! empty($GLOBALS['interim_login'])) {
        return;
    }

    $settings = mozzy_assistance_branding_settings();
    $services = $settings['login_services'] === '' ? [] : explode("\n", $settings['login_services']);
    $has_services = $settings['login_headline'] || $settings['login_intro'] || $services;
    $has_contact = $settings['login_address'] || $settings['login_phone'] || $settings['login_email'] || $settings['login_website'];
    if (! $has_services && ! $has_contact) {
        return;
    }

    $directions = $settings['login_address'] ? rawurlencode(mozzy_assistance_branding_format_address($settings, true)) : '';
    ?>
    <aside class="mozzy-login-details" aria-label="<?php esc_attr_e('Agency information', 'mozzy-assistance'); ?>">
            <?php if ($has_services) : ?>
                <details class="mozzy-login-detail" name="mozzy-login-agency">
                    <summary><span class="mozzy-login-summary-label"><?php echo wp_kses(mozzy_assistance_branding_login_icon('services'), mozzy_assistance_branding_icon_allowed_html()); ?><?php esc_html_e('How we can help', 'mozzy-assistance'); ?></span></summary>
                    <div class="mozzy-login-detail-content">
                    <?php if ($settings['login_headline']) : ?><h2><?php echo esc_html($settings['login_headline']); ?></h2><?php endif; ?>
                    <?php if ($settings['login_intro']) : ?><p class="mozzy-login-intro"><?php echo esc_html($settings['login_intro']); ?></p><?php endif; ?>
                    <?php if ($services) : ?>
                    <ul>
                        <?php foreach ($services as $service) : ?>
                            <li><?php echo esc_html($service); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                    </div>
                </details>
            <?php endif; ?>
            <?php if ($has_contact) : ?>
                <details class="mozzy-login-detail mozzy-login-contact" name="mozzy-login-agency">
                    <summary><span class="mozzy-login-summary-label"><?php echo wp_kses(mozzy_assistance_branding_login_icon('team'), mozzy_assistance_branding_icon_allowed_html()); ?><?php esc_html_e('Talk to the team', 'mozzy-assistance'); ?></span></summary>
                    <div class="mozzy-login-detail-content">
                    <?php if ($settings['login_phone']) : ?><p><span class="mozzy-login-contact-icon"><?php echo wp_kses(mozzy_assistance_branding_login_icon('phone'), mozzy_assistance_branding_icon_allowed_html()); ?></span><a href="<?php echo esc_url('tel:'.preg_replace('/[^0-9+]/', '', $settings['login_phone'])); ?>"><span class="screen-reader-text"><?php esc_html_e('Call', 'mozzy-assistance'); ?>: </span><?php echo esc_html($settings['login_phone']); ?></a></p><?php endif; ?>
                    <?php if ($settings['login_email']) : ?><p><span class="mozzy-login-contact-icon"><?php echo wp_kses(mozzy_assistance_branding_login_icon('email'), mozzy_assistance_branding_icon_allowed_html()); ?></span><a href="<?php echo esc_url('mailto:'.$settings['login_email']); ?>"><span class="screen-reader-text"><?php esc_html_e('Email', 'mozzy-assistance'); ?>: </span><?php echo esc_html($settings['login_email']); ?></a></p><?php endif; ?>
                    <?php if ($settings['login_address']) : ?>
                        <p><span class="mozzy-login-contact-icon"><?php echo wp_kses(mozzy_assistance_branding_login_icon('visit'), mozzy_assistance_branding_icon_allowed_html()); ?></span><span class="mozzy-login-address"><span class="screen-reader-text"><?php esc_html_e('Visit', 'mozzy-assistance'); ?>: </span><span class="mozzy-login-address-text"><?php echo esc_html($settings['login_address']); ?></span><a class="mozzy-login-address-link" data-mozzy-address-directions
                            href="<?php echo esc_url('https://www.google.com/maps/dir/?api=1&destination='.$directions); ?>"
                            data-google-directions="<?php echo esc_url('https://www.google.com/maps/dir/?api=1&destination='.$directions); ?>"
                            data-apple-directions="<?php echo esc_url('https://maps.apple.com/?daddr='.$directions); ?>"
                            target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e('Open directions in Google Maps', 'mozzy-assistance'); ?>"><?php echo esc_html($settings['login_address']); ?></a></span></p>
                        <div class="mozzy-login-directions">
                            <a href="<?php echo esc_url('https://www.google.com/maps/dir/?api=1&destination='.$directions); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Google Maps', 'mozzy-assistance'); ?> <span aria-hidden="true">↗</span></a>
                            <a href="<?php echo esc_url('https://maps.apple.com/?daddr='.$directions); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Apple Maps', 'mozzy-assistance'); ?> <span aria-hidden="true">↗</span></a>
                        </div>
                    <?php endif; ?>
                    <?php if ($settings['login_website']) : ?><p><span class="mozzy-login-contact-icon"><?php echo wp_kses(mozzy_assistance_branding_login_icon('website'), mozzy_assistance_branding_icon_allowed_html()); ?></span><a href="<?php echo esc_url($settings['login_website']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Explore our work', 'mozzy-assistance'); ?> <span aria-hidden="true">↗</span></a></p><?php endif; ?>
                    </div>
                </details>
            <?php endif; ?>
    </aside>
    <?php
});

add_filter('login_message', function ($message) {
    if (! mozzy_assistance_branding_enabled()) {
        return $message;
    }

    $settings = mozzy_assistance_branding_settings();
    $name = $settings['login_business_name'] ?: get_bloginfo('name');
    $logo_id = $settings['logo_'.$settings['mode'].'_id'];
    if (! mozzy_assistance_branding_logo_url($logo_id)) {
        $logo_id = $settings['logo_light_id'];
    }
    $logo_url = $logo_id ? (string) wp_get_attachment_image_url($logo_id, 'full') : '';
    $brand = $logo_url
        ? '<img src="'.esc_url($logo_url).'" alt="'.esc_attr($name).'">'
        : '<strong>'.esc_html($name).'</strong>';

    if (! empty($GLOBALS['interim_login'])) {
        return '<div class="mozzy-login-form-intro mozzy-session-intro"><div class="mozzy-login-brand-row">'.$brand.'</div><h2 data-mozzy-session-title>'.esc_html__('Welcome back', 'mozzy-assistance').'</h2><p data-mozzy-session-message>'.esc_html__('Your session has expired. Please sign in again to continue.', 'mozzy-assistance').'</p></div>'.$message;
    }

    $home_label = __('Return to home', 'mozzy-assistance');
    $home_link = '<a class="mozzy-login-home-link" href="'.esc_url(home_url('/')).'" aria-label="'.esc_attr($home_label).'" data-tooltip="'.esc_attr($home_label).'">'.mozzy_assistance_branding_login_icon('back').'</a>';

    return '<div class="mozzy-login-form-intro">'.$home_link.'<div class="mozzy-login-brand-row"><a class="mozzy-login-brand-logo" href="'.esc_url(home_url('/')).'">'.$brand.'</a><span>'.esc_html__('Client access', 'mozzy-assistance').'</span></div></div>'.$message;
}, PHP_INT_MAX);

add_filter('login_site_html_link', function ($html_link) {
    if (! mozzy_assistance_branding_enabled()) {
        return $html_link;
    }

    return '';
});

add_filter('login_headerurl', function ($url) {
    return mozzy_assistance_branding_enabled() ? home_url('/') : $url;
});

add_filter('login_headertext', function ($text) {
    if (! mozzy_assistance_branding_enabled()) {
        return $text;
    }

    $name = mozzy_assistance_branding_settings()['login_business_name'];

    return $name ?: get_bloginfo('name');
});

add_filter('wp_login_errors', function ($errors) {
    if (is_wp_error($errors)) {
        $codes = $errors->get_error_codes();
        $GLOBALS['mozzy_login_notice_status'] = array_intersect($codes, ['expired', 'enter_recovery_mode']) ? 'warning'
            : (array_intersect($codes, ['loggedout', 'updated']) ? 'success' : 'info');
    }
    return $errors;
}, 99);

add_action('login_enqueue_scripts', function () {
    if (! mozzy_assistance_branding_enabled()) {
        return;
    }

    $settings = mozzy_assistance_branding_settings();
    $logo_id = $settings['logo_'.$settings['mode'].'_id'];
    if (! mozzy_assistance_branding_logo_url($logo_id)) {
        $logo_id = $settings['logo_light_id'];
    }
    $logo_url = $logo_id ? (string) wp_get_attachment_image_url($logo_id, 'full') : '';
    wp_enqueue_style('mozzy-assistance-branding-login', MOZZY_ASSISTANCE_URL.'assets/branding/login.css', [], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding-login-backgrounds', MOZZY_ASSISTANCE_URL.'assets/branding/login-backgrounds.css', ['mozzy-assistance-branding-login'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_script('mozzy-assistance-branding-login', MOZZY_ASSISTANCE_URL.'assets/branding/login.js', [], MOZZY_ASSISTANCE_VERSION, true);
    wp_localize_script('mozzy-assistance-branding-login', 'mozzyLoginLabels', [
        'logging' => __('Logging now..', 'mozzy-assistance'),
        'dismissNotice' => __('Dismiss notice', 'mozzy-assistance'),
        'signedOutTitle' => __('You’ve been signed out', 'mozzy-assistance'),
        'signedOutMessage' => __('Sign in again to continue where you left off.', 'mozzy-assistance'),
        'signInAgain' => __('Sign in again', 'mozzy-assistance'),
        'noticeStatus' => $GLOBALS['mozzy_login_notice_status'] ?? 'info',
        'appleDirections' => __('Open directions in Apple Maps', 'mozzy-assistance'),
        'googleDirections' => __('Open directions in Google Maps', 'mozzy-assistance'),
    ]);
    $css = 'body.login.mozzy-login-theme{--creative-brand:'.$settings['primary'].';--creative-brand-hover:'.$settings['secondary'].';}';
    if ($logo_url) {
        $metadata = wp_get_attachment_metadata($logo_id);
        $width = is_array($metadata) ? absint($metadata['width'] ?? 0) : 0;
        $height = is_array($metadata) ? absint($metadata['height'] ?? 0) : 0;
        $css .= 'body.login.mozzy-login-theme #login h1 a{background-image:url('.wp_json_encode(esc_url_raw($logo_url)).');';
        if ($width && $height) {
            $scale = min(1, 280 / $width, 64 / $height);
            $css .= '--mozzy-login-logo-width:'.max(1, (int) round($width * $scale)).'px;';
            $css .= '--mozzy-login-logo-height:'.max(1, (int) round($height * $scale)).'px;';
        }
        $css .= '}';
    }
    wp_add_inline_style('mozzy-assistance-branding-login', $css);
});

add_action('admin_menu', function () {
    add_submenu_page(
        'geckada',
        __('Admin Branding', 'mozzy-assistance'),
        __('Branding', 'mozzy-assistance'),
        'mozzy_access_branding',
        'geckada-branding',
        'mozzy_assistance_render_branding_page'
    );
}, 20);

function mozzy_assistance_branding_logo_url($logo_id)
{
    $logo_id = absint($logo_id);
    if (! $logo_id || ! wp_attachment_is_image($logo_id)) {
        return '';
    }

    return (string) (wp_get_attachment_image_url($logo_id, 'full') ?: wp_get_attachment_url($logo_id));
}

function mozzy_assistance_render_branding_page()
{
    if (! mozzy_assistance_access_allowed('branding')) {
        wp_die(esc_html__('You are not allowed to manage branding.', 'mozzy-assistance'));
    }

    $settings = mozzy_assistance_branding_settings();
    $agency_sync = (array) get_option('mozzy_assistance_branding_sync', []);
    $workspace_branding_url = mozzy_assistance_workspace_branding_url();
    ?>
    <div class="wrap mozzy-branding-settings">
        <?php if (! empty($agency_sync['version'])) : ?>
            <div class="notice notice-info"><p>
                <?php
                /* translators: 1: Agency name, 2: Last synchronization time in UTC. */
                echo esc_html(sprintf(__('Login and admin branding is managed by %1$s. Last synced: %2$s UTC. Managed fields are read-only here; configure project overrides in Geckada.', 'mozzy-assistance'), $agency_sync['managed_by'] ?? 'your agency', $agency_sync['synced_at'] ?? 'unknown')); ?>
                <?php if (! empty($agency_sync['project_url'])) : ?><a href="<?php echo esc_url($agency_sync['project_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open Geckada project', 'mozzy-assistance'); ?></a><?php endif; ?>
            </p></div>
        <?php endif; ?>
        <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This read-only flag displays a save confirmation. ?>
        <?php if (isset($_GET['updated']) && is_string($_GET['updated']) && sanitize_text_field(wp_unslash($_GET['updated'])) === '1') : ?>
            <div data-geckada-toast role="status"><p><?php esc_html_e('Branding settings saved.', 'mozzy-assistance'); ?></p></div>
        <?php endif; ?>
        <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
        <div class="mozzy-branding-header">
            <h1><?php esc_html_e('Admin Branding', 'mozzy-assistance'); ?></h1>
            <button type="submit" id="submit" class="button button-primary mozzy-branding-save" form="mozzy-branding-form" data-mozzy-save-label="<?php esc_attr_e('Save Branding', 'mozzy-assistance'); ?>" data-mozzy-saving-label="<?php esc_attr_e('Saving', 'mozzy-assistance'); ?>" aria-live="polite"><span data-mozzy-save-text><?php esc_html_e('Save Branding', 'mozzy-assistance'); ?></span><span class="mozzy-save-spinner" aria-hidden="true"></span></button>
        </div>
        <p><?php esc_html_e('Style the WordPress dashboard, login page, and toolbar shown to logged-in visitors on your website.', 'mozzy-assistance'); ?></p>
        <?php if (mozzy_assistance_branding_bypass()) : ?>
            <div class="notice notice-info"><p><?php esc_html_e('Geckada styling is off for this page only. Save the settings below to make a lasting change.', 'mozzy-assistance'); ?></p></div>
        <?php endif; ?>
        <form id="mozzy-branding-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-managed-fields="<?php echo esc_attr(wp_json_encode($agency_sync['managed_fields'] ?? [])); ?>">
            <input type="hidden" name="action" value="mozzy_assistance_save_branding">
            <?php wp_nonce_field('mozzy_assistance_save_branding'); ?>
            <section class="mozzy-branding-section" aria-labelledby="mozzy-section-admin"><h2 id="mozzy-section-admin"><?php esc_html_e('Admin theme', 'mozzy-assistance'); ?></h2>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php esc_html_e('Branding', 'mozzy-assistance'); ?></th><td>
                    <label class="mozzy-setting-switch"><input type="checkbox" name="enabled" value="yes" role="switch" data-mozzy-admin-theme-switch <?php checked($settings['enabled'], 'yes'); ?>><span class="mozzy-switch-track" aria-hidden="true"></span><span><?php esc_html_e('Enable admin branding', 'mozzy-assistance'); ?></span></label>
                    <div class="mozzy-workspace-branding-note">
                        <p class="description"><?php esc_html_e('Manage branding across your active WordPress connections in Geckada → Workspace → Branding. Select the sites to update, then publish once. Included with Pro and Agency.', 'mozzy-assistance'); ?></p>
                        <?php if ($workspace_branding_url) : ?>
                        <a href="<?php echo esc_url($workspace_branding_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Manage workspace branding', 'mozzy-assistance'); ?> <span aria-hidden="true">↗</span><span class="screen-reader-text"><?php esc_html_e(' (opens in a new tab)', 'mozzy-assistance'); ?></span></a>
                        <?php else : ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=geckada')); ?>"><?php esc_html_e('Open Overview to connect or refresh workspace details', 'mozzy-assistance'); ?> <span aria-hidden="true">→</span></a>
                        <?php endif; ?>
                    </div>
                </td></tr>
            </table></section>
            <?php if ($settings['enabled'] === 'yes') : ?>
            <section class="mozzy-branding-section" aria-labelledby="mozzy-section-identity"><h2 id="mozzy-section-identity"><?php esc_html_e('Logos & favicon', 'mozzy-assistance'); ?></h2>
            <table class="form-table" role="presentation">
                <?php foreach (['light' => __('Light mode', 'mozzy-assistance'), 'dark' => __('Dark mode', 'mozzy-assistance')] as $mode => $label) :
                    $logo_url = mozzy_assistance_branding_logo_url($settings['logo_'.$mode.'_id']);
                    ?>
                    <tr><th scope="row"><label for="mozzy-brand-logo-choose-<?php echo esc_attr($mode); ?>"><?php echo esc_html($label); ?></label></th><td>
                        <div class="mozzy-brand-logo-picker" data-mozzy-logo-picker data-mode="<?php echo esc_attr($mode); ?>">
                            <input type="hidden" id="mozzy-brand-logo-<?php echo esc_attr($mode); ?>" name="logo_<?php echo esc_attr($mode); ?>_id" value="<?php echo esc_attr((string) $settings['logo_'.$mode.'_id']); ?>" data-mozzy-logo-id>
                            <img src="<?php echo esc_url($logo_url); ?>" alt="" <?php if (! $logo_url) { ?>hidden<?php } ?> data-mozzy-logo-preview>
                            <button type="button" id="mozzy-brand-logo-choose-<?php echo esc_attr($mode); ?>" class="button" data-mozzy-logo-select data-choose-label="<?php echo esc_attr__('Choose logo', 'mozzy-assistance'); ?>" data-change-label="<?php echo esc_attr__('Change logo', 'mozzy-assistance'); ?>"><?php echo esc_html($logo_url ? __('Change logo', 'mozzy-assistance') : __('Choose logo', 'mozzy-assistance')); ?></button>
                        </div>
                        <p class="description"><?php echo esc_html($mode === 'dark' ? __('Use a logo that is easy to see on dark backgrounds.', 'mozzy-assistance') : __('Use an image at least 560 pixels wide for a sharp login logo.', 'mozzy-assistance')); ?></p>
                    </td></tr>
                <?php endforeach; ?>
                <tr><th scope="row"><label for="mozzy-agency-favicon-choose"><?php esc_html_e('Agency favicon', 'mozzy-assistance'); ?></label></th><td>
                    <?php $favicon_url = mozzy_assistance_branding_logo_url($settings['agency_favicon_id']); ?>
                    <div class="mozzy-brand-logo-picker mozzy-brand-favicon-picker" data-mozzy-logo-picker data-mode="favicon" data-media-title="<?php esc_attr_e('Choose agency favicon', 'mozzy-assistance'); ?>">
                        <input type="hidden" id="mozzy-agency-favicon" name="agency_favicon_id" value="<?php echo esc_attr((string) $settings['agency_favicon_id']); ?>" data-mozzy-logo-id>
                        <img src="<?php echo esc_url($favicon_url); ?>" alt="" <?php if (! $favicon_url) { ?>hidden<?php } ?> data-mozzy-logo-preview>
                        <button type="button" id="mozzy-agency-favicon-choose" class="button" data-mozzy-logo-select data-choose-label="<?php esc_attr_e('Choose favicon', 'mozzy-assistance'); ?>" data-change-label="<?php esc_attr_e('Change favicon', 'mozzy-assistance'); ?>"><?php echo esc_html($favicon_url ? __('Change favicon', 'mozzy-assistance') : __('Choose favicon', 'mozzy-assistance')); ?></button>
                    </div>
                    <p class="description"><?php esc_html_e('Use a square image, ideally 512 × 512 pixels. It appears in login and wp-admin browser tabs. The public website keeps its own site icon.', 'mozzy-assistance'); ?></p>
                </td></tr>
            </table></section>
            <section class="mozzy-branding-section" aria-labelledby="mozzy-section-colours"><h2 id="mozzy-section-colours"><?php esc_html_e('Colours & appearance', 'mozzy-assistance'); ?></h2>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php esc_html_e('Colours from logo', 'mozzy-assistance'); ?></th><td>
                    <button type="button" class="button" data-mozzy-logo-colors <?php if (! mozzy_assistance_branding_logo_url($settings['logo_light_id'])) { ?>hidden<?php } ?>><?php esc_html_e('Match logo colours', 'mozzy-assistance'); ?></button>
                    <p class="description" data-mozzy-color-status role="status" aria-live="polite" hidden></p>
                </td></tr>
                <tr><th scope="row"><label for="mozzy-brand-primary"><?php esc_html_e('Primary colour', 'mozzy-assistance'); ?></label></th><td>
                    <input id="mozzy-brand-primary" name="primary" type="color" value="<?php echo esc_attr($settings['primary']); ?>">
                    <p class="description"><?php esc_html_e('Main buttons, links, and menu icons.', 'mozzy-assistance'); ?></p>
                </td></tr>
                <tr><th scope="row"><label for="mozzy-brand-secondary"><?php esc_html_e('Secondary colour', 'mozzy-assistance'); ?></label></th><td>
                    <input id="mozzy-brand-secondary" name="secondary" type="color" value="<?php echo esc_attr($settings['secondary']); ?>">
                    <p class="description"><?php esc_html_e('Hover and active accents.', 'mozzy-assistance'); ?></p>
                </td></tr>
                <tr><th scope="row"><label for="mozzy-icon-style"><?php esc_html_e('Icon style', 'mozzy-assistance'); ?></label></th><td>
                    <select id="mozzy-icon-style" name="icon_style" data-mozzy-icon-style aria-describedby="mozzy-icon-style-help">
                        <option value="material" <?php selected($settings['icon_style'], 'material'); ?>><?php esc_html_e('Google Material Rounded', 'mozzy-assistance'); ?></option>
                        <option value="lucide" <?php selected($settings['icon_style'], 'lucide'); ?>><?php esc_html_e('Lucide', 'mozzy-assistance'); ?></option>
                        <option value="phosphor" <?php selected($settings['icon_style'], 'phosphor'); ?>><?php esc_html_e('Phosphor Regular', 'mozzy-assistance'); ?></option>
                        <option value="twentytwo" <?php selected($settings['icon_style'], 'twentytwo'); ?>><?php esc_html_e('TwentyTwo', 'mozzy-assistance'); ?></option>
                        <option value="wordpress" <?php selected($settings['icon_style'], 'wordpress'); ?>><?php esc_html_e('WordPress original', 'mozzy-assistance'); ?></option>
                    </select>
                    <p class="description" id="mozzy-icon-style-help"><?php esc_html_e('Preview your navigation icons before saving. Material Rounded is the default for new configurations. Icons are included locally; logos stay unchanged.', 'mozzy-assistance'); ?></p>
                    <div class="mozzy-icon-preview" data-mozzy-icon-preview="<?php echo esc_attr($settings['icon_style']); ?>" role="group" aria-label="<?php esc_attr_e('Icon style preview', 'mozzy-assistance'); ?>">
                        <?php foreach (['dashboard' => __('Dashboard', 'mozzy-assistance'), 'edit_note' => __('Posts', 'mozzy-assistance'), 'perm_media' => __('Media', 'mozzy-assistance'), 'settings' => __('Settings', 'mozzy-assistance')] as $icon => $label) : ?>
                            <span class="mozzy-icon-preview-item"><span class="mozzy-icon-sample" data-icon="<?php echo esc_attr($icon); ?>" aria-hidden="true"></span><span><?php echo esc_html($label); ?></span></span>
                        <?php endforeach; ?>
                    </div>
                </td></tr>
                <tr><th scope="row"><?php esc_html_e('Display mode', 'mozzy-assistance'); ?></th><td>
                    <fieldset class="mozzy-display-mode"><legend class="screen-reader-text"><?php esc_html_e('Display mode', 'mozzy-assistance'); ?></legend>
                        <label><input type="radio" name="mode" value="light" <?php checked($settings['mode'], 'light'); ?>><span><?php esc_html_e('Light', 'mozzy-assistance'); ?></span></label>
                        <label><input type="radio" name="mode" value="dark" <?php checked($settings['mode'], 'dark'); ?>><span><?php esc_html_e('Dark', 'mozzy-assistance'); ?></span></label>
                    </fieldset>
                </td></tr>
            </table></section>
            <section class="mozzy-branding-section" aria-labelledby="mozzy-section-background"><h2 id="mozzy-section-background"><?php esc_html_e('Login background', 'mozzy-assistance'); ?></h2>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php esc_html_e('Animation', 'mozzy-assistance'); ?></th><td>
                    <div class="mozzy-login-background-carousel" data-mozzy-background-carousel>
                    <div class="mozzy-login-background-controls">
                        <div>
                            <button type="button" data-mozzy-background-previous aria-controls="mozzy-login-background-options" aria-label="<?php esc_attr_e('Previous backgrounds', 'mozzy-assistance'); ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m14 6-6 6 6 6"/></svg></button>
                            <button type="button" data-mozzy-background-next aria-controls="mozzy-login-background-options" aria-label="<?php esc_attr_e('Next backgrounds', 'mozzy-assistance'); ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m10 6 6 6-6 6"/></svg></button>
                        </div>
                    </div>
                    <fieldset id="mozzy-login-background-options" class="mozzy-login-background-options <?php echo $settings['mode'] === 'dark' ? 'mozzy-login-background-options-dark' : ''; ?>">
                        <legend class="screen-reader-text"><?php esc_html_e('Login background', 'mozzy-assistance'); ?></legend>
                        <?php foreach ([
                            'dots' => [__('Drifting Dots', 'mozzy-assistance'), __('The current pattern, moving gently to the right.', 'mozzy-assistance')],
                            'aurora' => [__('Soft Aurora', 'mozzy-assistance'), __('Soft colour clouds drifting across the screen.', 'mozzy-assistance')],
                            'mesh' => [__('Fine Mesh', 'mozzy-assistance'), __('A quiet architectural grid in motion.', 'mozzy-assistance')],
                            'contours' => [__('Contour Flow', 'mozzy-assistance'), __('Soft topographic rings that ebb and flow.', 'mozzy-assistance')],
                            'spotlight' => [__('Soft Spotlight', 'mozzy-assistance'), __('A diffused glow moving gently between corners.', 'mozzy-assistance')],
                        ] as $background => [$title, $description]) : ?>
                            <div class="mozzy-login-background-option">
                                <input id="mozzy-background-<?php echo esc_attr($background); ?>" type="radio" name="login_background" value="<?php echo esc_attr($background); ?>" <?php checked($settings['login_background'], $background); ?>>
                                <span class="mozzy-login-background-tick" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m5 12 4 4L19 6"/></svg></span>
                                <button type="button" class="mozzy-login-background-preview mozzy-login-background-<?php echo esc_attr($background); ?>" data-mozzy-background-open="<?php echo esc_attr($background); ?>" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: Login background name. */
                                    __('Preview %s', 'mozzy-assistance'), $title)); ?>">
                                    <?php $preview_base = MOZZY_ASSISTANCE_URL.'assets/branding/backgrounds/'.$background; ?>
                                    <video data-mozzy-background-preview muted loop playsinline preload="none" tabindex="-1"
                                        src="<?php echo esc_url($preview_base.'-'.$settings['mode'].'.webm'.'?ver='.MOZZY_ASSISTANCE_VERSION); ?>"
                                        poster="<?php echo esc_url($preview_base.'-'.$settings['mode'].'.png'.'?ver='.MOZZY_ASSISTANCE_VERSION); ?>"
                                        data-light-src="<?php echo esc_url($preview_base.'-light.webm'.'?ver='.MOZZY_ASSISTANCE_VERSION); ?>"
                                        data-dark-src="<?php echo esc_url($preview_base.'-dark.webm'.'?ver='.MOZZY_ASSISTANCE_VERSION); ?>"
                                        data-light-poster="<?php echo esc_url($preview_base.'-light.png'.'?ver='.MOZZY_ASSISTANCE_VERSION); ?>"
                                        data-dark-poster="<?php echo esc_url($preview_base.'-dark.png'.'?ver='.MOZZY_ASSISTANCE_VERSION); ?>"></video>
                                </button>
                                <label for="mozzy-background-<?php echo esc_attr($background); ?>">
                                <span class="mozzy-login-background-option-title"><?php echo esc_html($title); ?></span>
                                <span class="mozzy-login-background-option-description"><?php echo esc_html($description); ?></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </fieldset>
                    </div>
                    <p class="description"><?php esc_html_e('Click a thumbnail for a large live preview. Click its name to select it.', 'mozzy-assistance'); ?></p>
                </td></tr>
            </table></section>
            <section class="mozzy-branding-section" aria-labelledby="mozzy-section-agency"><h2 id="mozzy-section-agency"><?php esc_html_e('Agency details', 'mozzy-assistance'); ?></h2>
            <table class="form-table" role="presentation">

                <tr><th scope="row"><label for="mozzy-login-business-name"><?php esc_html_e('Agency name', 'mozzy-assistance'); ?></label></th><td>
                    <input class="regular-text" id="mozzy-login-business-name" name="login_business_name" type="text" value="<?php echo esc_attr($settings['login_business_name']); ?>" placeholder="<?php esc_attr_e('e.g. 121creative Townsville', 'mozzy-assistance'); ?>">
                </td></tr>
                <tr><th scope="row"><label for="mozzy-login-headline"><?php esc_html_e('Agency headline', 'mozzy-assistance'); ?></label></th><td>
                    <input class="large-text" id="mozzy-login-headline" name="login_headline" type="text" value="<?php echo esc_attr($settings['login_headline']); ?>" placeholder="<?php esc_attr_e('e.g. Big ideas for growing brands.', 'mozzy-assistance'); ?>">
                </td></tr>
                <tr><th scope="row"><label for="mozzy-login-intro"><?php esc_html_e('Short introduction', 'mozzy-assistance'); ?></label></th><td>
                    <textarea class="large-text" id="mozzy-login-intro" name="login_intro" rows="3" placeholder="<?php esc_attr_e('Tell clients what else your agency can do for them.', 'mozzy-assistance'); ?>"><?php echo esc_textarea($settings['login_intro']); ?></textarea>
                </td></tr>
                <tr><th scope="row"><label for="mozzy-login-services"><?php esc_html_e('Services', 'mozzy-assistance'); ?></label></th><td>
                    <textarea class="large-text" id="mozzy-login-services" name="login_services" rows="6" placeholder="<?php esc_attr_e('One service per line', 'mozzy-assistance'); ?>"><?php echo esc_textarea($settings['login_services']); ?></textarea>
                    <p class="description"><?php esc_html_e('Enter up to 12 services, one per line.', 'mozzy-assistance'); ?></p>
                </td></tr>
            </table></section>
            <section class="mozzy-branding-section" aria-labelledby="mozzy-section-contact"><h2 id="mozzy-section-contact"><?php esc_html_e('Contact details', 'mozzy-assistance'); ?></h2>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php esc_html_e('Agency address', 'mozzy-assistance'); ?></th><td>
                    <div class="mozzy-address-fields" data-mozzy-address-fields>
                        <label class="mozzy-address-street" for="mozzy-login-street-address"><?php esc_html_e('Street Address', 'mozzy-assistance'); ?><input id="mozzy-login-street-address" name="login_street_address" type="text" autocomplete="address-line1" value="<?php echo esc_attr($settings['login_street_address']); ?>" placeholder="2/134 Charters Towers" data-mozzy-address-part="street"></label>
                        <label class="mozzy-address-type" for="mozzy-login-street-type"><?php esc_html_e('Street Type', 'mozzy-assistance'); ?><select id="mozzy-login-street-type" name="login_street_type" data-mozzy-address-part="type"><option value=""><?php esc_html_e('Select type', 'mozzy-assistance'); ?></option><?php foreach (mozzy_assistance_branding_street_types() as $type) : ?><option value="<?php echo esc_attr($type); ?>" <?php selected($settings['login_street_type'], $type); ?>><?php echo esc_html($type); ?></option><?php endforeach; ?></select></label>
                        <label class="mozzy-address-suburb" for="mozzy-login-suburb"><?php esc_html_e('Suburb', 'mozzy-assistance'); ?><input id="mozzy-login-suburb" name="login_suburb" type="text" autocomplete="address-level2" value="<?php echo esc_attr($settings['login_suburb']); ?>" data-mozzy-address-part="suburb"></label>
                        <label class="mozzy-address-postcode" for="mozzy-login-postcode"><?php esc_html_e('Post code', 'mozzy-assistance'); ?><input id="mozzy-login-postcode" name="login_postcode" type="text" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="postal-code" value="<?php echo esc_attr($settings['login_postcode']); ?>" data-mozzy-address-part="postcode"></label>
                        <label class="mozzy-address-state" for="mozzy-login-state"><?php esc_html_e('State', 'mozzy-assistance'); ?><select id="mozzy-login-state" name="login_state" autocomplete="address-level1" data-mozzy-address-part="state"><option value=""><?php esc_html_e('Select state', 'mozzy-assistance'); ?></option><?php foreach (mozzy_assistance_branding_states() as $code => $state) : ?><option value="<?php echo esc_attr($code); ?>" <?php selected($settings['login_state'], $code); ?>><?php echo esc_html($state); ?> (<?php echo esc_html($code); ?>)</option><?php endforeach; ?></select></label>
                        <div class="mozzy-address-verification"><button type="button" class="button<?php echo $settings['login_address_verified'] ? ' is-verified' : ''; ?>" data-mozzy-address-verify data-verified-label="<?php esc_attr_e('Address verified!', 'mozzy-assistance'); ?>" data-verify-label="<?php esc_attr_e('Address verification', 'mozzy-assistance'); ?>" aria-live="polite"><?php echo esc_html($settings['login_address_verified'] ? __('Address verified!', 'mozzy-assistance') : __('Address verification', 'mozzy-assistance')); ?></button><span data-mozzy-address-status role="status" hidden data-incomplete-label="<?php esc_attr_e('Enter the street, suburb, state and a four-digit post code first.', 'mozzy-assistance'); ?>"></span></div>
                        <input type="hidden" name="login_address_verified" value="<?php echo esc_attr($settings['login_address_verified']); ?>" data-mozzy-address-confirmed>
                    </div>
                </td></tr>
                <tr><th scope="row"><label for="mozzy-login-phone"><?php esc_html_e('Contact phone', 'mozzy-assistance'); ?></label></th><td>
                    <input class="regular-text" id="mozzy-login-phone" name="login_phone" type="tel" value="<?php echo esc_attr($settings['login_phone']); ?>">
                </td></tr>
                <tr><th scope="row"><label for="mozzy-login-email"><?php esc_html_e('Contact email', 'mozzy-assistance'); ?></label></th><td>
                    <input class="regular-text" id="mozzy-login-email" name="login_email" type="email" value="<?php echo esc_attr($settings['login_email']); ?>">
                </td></tr>
                <tr><th scope="row"><label for="mozzy-login-website"><?php esc_html_e('Agency website', 'mozzy-assistance'); ?></label></th><td>
                    <input class="regular-text" id="mozzy-login-website" name="login_website" type="url" value="<?php echo esc_attr($settings['login_website']); ?>" placeholder="https://">
                </td></tr>
            </table></section>
            <?php endif; ?>
        </form>
        <dialog class="mozzy-background-dialog" data-mozzy-background-dialog aria-labelledby="mozzy-background-dialog-title">
            <div class="mozzy-background-dialog-heading"><h2 id="mozzy-background-dialog-title" data-mozzy-background-title></h2><button type="button" data-mozzy-background-close aria-label="<?php esc_attr_e('Close background preview', 'mozzy-assistance'); ?>">×</button></div>
            <div class="mozzy-background-stage"><div class="mozzy-login-background-live" data-mozzy-background-live aria-hidden="true"></div></div>
            <div class="mozzy-background-dialog-footer"><button type="button" class="button" data-mozzy-background-play data-play-label="<?php esc_attr_e('Play animation', 'mozzy-assistance'); ?>" data-pause-label="<?php esc_attr_e('Pause animation', 'mozzy-assistance'); ?>"><?php esc_html_e('Pause animation', 'mozzy-assistance'); ?></button><button type="button" class="button button-primary" data-mozzy-background-use><?php esc_html_e('Use this background', 'mozzy-assistance'); ?></button></div>
        </dialog>
        <dialog class="mozzy-address-dialog" data-mozzy-address-dialog aria-labelledby="mozzy-address-dialog-title">
            <div class="mozzy-address-dialog-heading"><h2 id="mozzy-address-dialog-title"><?php esc_html_e('Confirm your agency address', 'mozzy-assistance'); ?></h2><button type="button" data-mozzy-address-close aria-label="<?php esc_attr_e('Close address verification', 'mozzy-assistance'); ?>">×</button></div>
            <p data-mozzy-address-dialog-address></p>
            <iframe data-mozzy-address-map title="<?php esc_attr_e('Agency address map preview', 'mozzy-assistance'); ?>" referrerpolicy="no-referrer" allowfullscreen></iframe>
            <p class="description"><?php esc_html_e('Check that the pin marks your agency’s location. This confirmation records your review of the map.', 'mozzy-assistance'); ?></p>
            <div class="mozzy-address-dialog-footer"><a data-mozzy-address-map-link href="https://www.google.com/maps" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open full map', 'mozzy-assistance'); ?> ↗</a><div><button type="button" class="button" data-mozzy-address-close><?php esc_html_e('Cancel', 'mozzy-assistance'); ?></button><button type="button" class="button button-primary" data-mozzy-address-confirm><?php esc_html_e('Confirm this address', 'mozzy-assistance'); ?></button></div></div>
        </dialog>
    </div>
    <?php
}

add_action('admin_post_mozzy_assistance_save_branding', function () {
    if (! mozzy_assistance_access_allowed('branding')) {
        wp_die(esc_html__('You are not allowed to manage branding.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_save_branding');

    $previous = mozzy_assistance_branding_settings();
    $logo_ids = [];
    foreach (['light', 'dark'] as $logo_mode) {
        $key = 'logo_'.$logo_mode.'_id';
        if (! isset($_POST[$key])) {
            $logo_ids[$key] = $previous[$key];
            continue;
        }
        $id = is_scalar($_POST[$key]) ? absint(wp_unslash($_POST[$key])) : 0;
        $logo_ids[$key] = $id && wp_attachment_is_image($id) ? $id : 0;
    }
    $favicon_id = $previous['agency_favicon_id'];
    if (isset($_POST['agency_favicon_id']) && is_scalar($_POST['agency_favicon_id'])) {
        $id = absint(wp_unslash($_POST['agency_favicon_id']));
        $favicon_id = $id && wp_attachment_is_image($id) ? $id : 0;
    }
    $primary = isset($_POST['primary']) && is_string($_POST['primary']) ? sanitize_hex_color(wp_unslash($_POST['primary'])) : false;
    $secondary = isset($_POST['secondary']) && is_string($_POST['secondary']) ? sanitize_hex_color(wp_unslash($_POST['secondary'])) : false;
    $branding_fields_present = $previous['enabled'] === 'yes';
    $mode = $branding_fields_present
        ? (isset($_POST['mode']) && is_string($_POST['mode']) && sanitize_text_field(wp_unslash($_POST['mode'])) === 'dark' ? 'dark' : 'light')
        : $previous['mode'];
    $icon_style = $previous['icon_style'];
    if ($branding_fields_present && isset($_POST['icon_style']) && is_string($_POST['icon_style'])) {
        $submitted_icon_style = sanitize_key(wp_unslash($_POST['icon_style']));
        if (in_array($submitted_icon_style, ['material', 'lucide', 'phosphor', 'twentytwo', 'wordpress'], true)) $icon_style = $submitted_icon_style;
    }
    $appearance_when_off = 'wordpress';
    $login_background = $previous['login_background'];
    if ($branding_fields_present && isset($_POST['login_background']) && is_string($_POST['login_background'])) {
        $submitted_background = sanitize_key(wp_unslash($_POST['login_background']));
        if (in_array($submitted_background, ['dots', 'aurora', 'mesh', 'contours', 'spotlight'], true)) {
            $login_background = $submitted_background;
        }
    }
    $business_name = isset($_POST['login_business_name']) && is_string($_POST['login_business_name']) ? sanitize_text_field(wp_unslash($_POST['login_business_name'])) : $previous['login_business_name'];
    $headline = isset($_POST['login_headline']) && is_string($_POST['login_headline']) ? sanitize_text_field(wp_unslash($_POST['login_headline'])) : $previous['login_headline'];
    $intro = isset($_POST['login_intro']) && is_string($_POST['login_intro']) ? sanitize_textarea_field(wp_unslash($_POST['login_intro'])) : $previous['login_intro'];
    $services = isset($_POST['login_services']) && is_string($_POST['login_services']) ? mozzy_assistance_branding_services(wp_unslash($_POST['login_services'])) : $previous['login_services'];
    $address_parts = [];
    foreach (['login_street_address', 'login_street_type', 'login_suburb', 'login_postcode', 'login_state'] as $key) {
        $address_parts[$key] = isset($_POST[$key]) && is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : $previous[$key];
    }
    $address_parts = mozzy_assistance_branding_clean_address($address_parts);
    $address = mozzy_assistance_branding_format_address($address_parts);
    $address_verified = isset($_POST['login_address_verified']) && is_string($_POST['login_address_verified']) ? sanitize_text_field(wp_unslash($_POST['login_address_verified'])) : $previous['login_address_verified'];
    $address_verified = $address_verified === $address ? $address_verified : '';
    $phone = isset($_POST['login_phone']) && is_string($_POST['login_phone']) ? sanitize_text_field(wp_unslash($_POST['login_phone'])) : $previous['login_phone'];
    $email = isset($_POST['login_email']) && is_string($_POST['login_email']) ? sanitize_email(wp_unslash($_POST['login_email'])) : $previous['login_email'];
    $website = isset($_POST['login_website']) && is_string($_POST['login_website']) ? esc_url_raw(wp_unslash($_POST['login_website']), ['http', 'https']) : $previous['login_website'];

    $saved = array_merge($previous, [
        'enabled' => isset($_POST['enabled']) && is_string($_POST['enabled']) && sanitize_text_field(wp_unslash($_POST['enabled'])) === 'yes' ? 'yes' : 'no',
        'appearance_when_off' => $appearance_when_off,
        'icon_style' => $icon_style,
        'logo_light_id' => $logo_ids['logo_light_id'],
        'logo_dark_id' => $logo_ids['logo_dark_id'],
        'agency_favicon_id' => $favicon_id,
        'primary' => $primary ?: $previous['primary'],
        'secondary' => $secondary ?: $previous['secondary'],
        'mode' => $mode,
        'login_background' => $login_background,
        'login_business_name' => $business_name,
        'login_headline' => $headline,
        'login_intro' => $intro,
        'login_services' => $services,
        'login_address' => $address,
        'login_street_address' => $address_parts['login_street_address'],
        'login_street_type' => $address_parts['login_street_type'],
        'login_suburb' => $address_parts['login_suburb'],
        'login_postcode' => $address_parts['login_postcode'],
        'login_state' => $address_parts['login_state'],
        'login_address_verified' => $address_verified,
        'login_phone' => $phone,
        'login_email' => $email,
        'login_website' => $website,
    ]);
    $agency_sync = (array) get_option('mozzy_assistance_branding_sync', []);
    foreach ((array) ($agency_sync['managed_fields'] ?? []) as $field) {
        $key = in_array($field, ['logo_light', 'logo_dark', 'agency_favicon'], true)
            ? ($field === 'agency_favicon' ? 'agency_favicon_id' : $field.'_id') : $field;
        if (array_key_exists($key, $previous)) $saved[$key] = $previous[$key];
    }
    update_option('mozzy_assistance_branding', $saved, false);

    wp_safe_redirect(add_query_arg('updated', '1', admin_url('admin.php?page=geckada-branding')));
    exit;
});

add_action('admin_enqueue_scripts', function ($hook_suffix) {
    if (in_array($hook_suffix, ['geckada_page_geckada-branding', 'mozzy_page_geckada-branding'], true)) {
        wp_enqueue_media();
        wp_enqueue_script('mozzy-assistance-branding-settings', MOZZY_ASSISTANCE_URL.'assets/branding/settings.js', ['jquery'], MOZZY_ASSISTANCE_VERSION, true);
        wp_enqueue_style('mozzy-assistance-branding-settings', MOZZY_ASSISTANCE_URL.'assets/branding/settings.css', [], MOZZY_ASSISTANCE_VERSION);
        wp_enqueue_style('mozzy-assistance-branding-icons', MOZZY_ASSISTANCE_URL.'assets/branding/icons.css', ['dashicons'], MOZZY_ASSISTANCE_VERSION);
        wp_enqueue_style('mozzy-assistance-branding-material-icons', MOZZY_ASSISTANCE_URL.'assets/branding/material-icons.css', ['mozzy-assistance-branding-settings'], MOZZY_ASSISTANCE_VERSION);
        foreach (['lucide', 'phosphor'] as $icon_family) {
            wp_enqueue_style('mozzy-assistance-branding-'.$icon_family.'-icons', MOZZY_ASSISTANCE_URL.'assets/branding/'.$icon_family.'-icons.css', ['mozzy-assistance-branding-settings'], MOZZY_ASSISTANCE_VERSION);
        }
        wp_enqueue_style('mozzy-assistance-branding-login-backgrounds', MOZZY_ASSISTANCE_URL.'assets/branding/login-backgrounds.css', ['mozzy-assistance-branding-settings'], MOZZY_ASSISTANCE_VERSION);
    }

    if (! mozzy_assistance_branding_enabled()) {
        return;
    }

    $settings = mozzy_assistance_branding_settings();
    $base = MOZZY_ASSISTANCE_URL.'assets/branding/';
    if ($settings['icon_style'] === 'twentytwo') wp_enqueue_style('mozzy-assistance-branding-icons', $base.'icons.css', [], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding', $base.'admin.css', $settings['icon_style'] === 'twentytwo' ? ['mozzy-assistance-branding-icons'] : [], MOZZY_ASSISTANCE_VERSION);
    wp_add_inline_style('mozzy-assistance-branding', 'body.wp-admin.mozzy-admin-theme{--creative-brand:'.esc_attr($settings['primary']).';--creative-brand-hover:'.esc_attr($settings['secondary']).';}');
    wp_enqueue_script('mozzy-assistance-branding-reveal', $base.'reveal.js', [], MOZZY_ASSISTANCE_VERSION, false);
    if ($settings['mode'] === 'dark') {
        wp_enqueue_style('mozzy-assistance-branding-dark', $base.'dark.css', ['mozzy-assistance-branding'], MOZZY_ASSISTANCE_VERSION);
        if (defined('AVADA_VERSION') || defined('FUSION_BUILDER_VERSION')) {
            wp_enqueue_style('mozzy-assistance-branding-avada-dark', $base.'avada-dark.css', ['mozzy-assistance-branding-dark'], MOZZY_ASSISTANCE_VERSION);
        }
    }
    if ($settings['icon_style'] !== 'wordpress') wp_enqueue_style('mozzy-assistance-branding-sidebar-icons', $base.'sidebar-icons.css', [$settings['mode'] === 'dark' ? 'mozzy-assistance-branding-dark' : 'mozzy-assistance-branding'], MOZZY_ASSISTANCE_VERSION);
    if ($settings['icon_style'] !== 'wordpress') {
        wp_enqueue_style('mozzy-assistance-branding-plugin-compat', $base.'plugin-compat.css', ['mozzy-assistance-branding-sidebar-icons'], MOZZY_ASSISTANCE_VERSION);
    }
    if ($settings['icon_style'] === 'material') wp_enqueue_style('mozzy-assistance-branding-material-icons', $base.'material-icons.css', ['mozzy-assistance-branding-sidebar-icons'], MOZZY_ASSISTANCE_VERSION);
    if (in_array($settings['icon_style'], ['lucide', 'phosphor'], true)) wp_enqueue_style('mozzy-assistance-branding-'.$settings['icon_style'].'-icons', $base.$settings['icon_style'].'-icons.css', ['mozzy-assistance-branding-sidebar-icons'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding-toolbar-icons', $base.'toolbar-icons.css', [$settings['mode'] === 'dark' ? 'mozzy-assistance-branding-dark' : 'mozzy-assistance-branding'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding-toolbar-dropdown', $base.'toolbar-dropdown.css', ['mozzy-assistance-branding-toolbar-icons'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding-toolbar-profile', $base.'toolbar-profile.css', ['mozzy-assistance-branding-toolbar-dropdown'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding-logout', $base.'logout.css', ['mozzy-assistance-branding-toolbar-profile'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_script('mozzy-assistance-branding-logout', $base.'logout.js', [], MOZZY_ASSISTANCE_VERSION, true);
    wp_enqueue_script('mozzy-assistance-branding-navigation', $base.'navigation.js', [], MOZZY_ASSISTANCE_VERSION, true);
    wp_enqueue_style('mozzy-assistance-branding-session', $base.'session.css', [], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_script('mozzy-assistance-branding-session', $base.'session.js', ['jquery', 'heartbeat', 'wp-auth-check'], MOZZY_ASSISTANCE_VERSION, true);
    wp_enqueue_script('mozzy-assistance-branding-actions', $base.'actions.js', [], MOZZY_ASSISTANCE_VERSION, true);
}, 9999);

// Keep Geckada shell styles after other queued admin styles, preserving plugin feature assets.
add_action('admin_print_styles', function () {
    if (! mozzy_assistance_branding_enabled()) {
        return;
    }
    $styles = wp_styles();
    $mozzy = [];
    $other = [];
    foreach ($styles->queue as $handle) {
        if (strpos($handle, 'mozzy-assistance-branding') === 0) {
            $mozzy[] = $handle;
        } else {
            $other[] = $handle;
        }
    }
    $styles->queue = array_merge($other, $mozzy);
}, 19);

add_action('wp_enqueue_scripts', function () {
    if (! mozzy_assistance_branding_enabled() || ! is_admin_bar_showing()) {
        return;
    }

    $settings = mozzy_assistance_branding_settings();
    wp_enqueue_style('mozzy-assistance-branding-toolbar', MOZZY_ASSISTANCE_URL.'assets/branding/toolbar.css', ['admin-bar'], MOZZY_ASSISTANCE_VERSION);
    wp_add_inline_style('mozzy-assistance-branding-toolbar', 'body.mozzy-frontend-admin-bar{--creative-brand:'.esc_attr($settings['primary']).';--creative-brand-hover:'.esc_attr($settings['secondary']).';}');
    if ($settings['mode'] === 'dark') {
        wp_enqueue_style('mozzy-assistance-branding-toolbar-dark', MOZZY_ASSISTANCE_URL.'assets/branding/toolbar-dark.css', ['mozzy-assistance-branding-toolbar'], MOZZY_ASSISTANCE_VERSION);
    }
    wp_enqueue_style('mozzy-assistance-branding-toolbar-icons', MOZZY_ASSISTANCE_URL.'assets/branding/toolbar-icons.css', [$settings['mode'] === 'dark' ? 'mozzy-assistance-branding-toolbar-dark' : 'mozzy-assistance-branding-toolbar'], MOZZY_ASSISTANCE_VERSION);
    if ($settings['icon_style'] === 'material') wp_enqueue_style('mozzy-assistance-branding-material-icons', MOZZY_ASSISTANCE_URL.'assets/branding/material-icons.css', ['mozzy-assistance-branding-toolbar-icons'], MOZZY_ASSISTANCE_VERSION);
    if (in_array($settings['icon_style'], ['lucide', 'phosphor'], true)) wp_enqueue_style('mozzy-assistance-branding-'.$settings['icon_style'].'-icons', MOZZY_ASSISTANCE_URL.'assets/branding/'.$settings['icon_style'].'-icons.css', ['mozzy-assistance-branding-toolbar-icons'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding-toolbar-dropdown', MOZZY_ASSISTANCE_URL.'assets/branding/toolbar-dropdown.css', ['mozzy-assistance-branding-toolbar-icons'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding-toolbar-profile', MOZZY_ASSISTANCE_URL.'assets/branding/toolbar-profile.css', ['mozzy-assistance-branding-toolbar-dropdown'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding-logout', MOZZY_ASSISTANCE_URL.'assets/branding/logout.css', ['mozzy-assistance-branding-toolbar-profile'], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_script('mozzy-assistance-branding-logout', MOZZY_ASSISTANCE_URL.'assets/branding/logout.js', [], MOZZY_ASSISTANCE_VERSION, true);
}, 100);

add_action('admin_bar_menu', function ($bar) {
    if (! mozzy_assistance_branding_enabled()) {
        return;
    }

    $settings = mozzy_assistance_branding_settings();
    $logo_url = mozzy_assistance_branding_logo_url($settings['logo_'.$settings['mode'].'_id']);
    if (! $logo_url) { $logo_url = mozzy_assistance_branding_logo_url($settings['logo_light_id']); }
    if (! $logo_url) { $logo_url = mozzy_assistance_branding_logo_url($settings['logo_dark_id']); }
    if (! $logo_url) { return; }

    $bar->remove_node('wp-logo');
    $bar->add_node([
        'id' => 'mozzy-brand-logo',
        'title' => '<img src="'.esc_url($logo_url).'" alt="'.esc_attr(get_bloginfo('name')).'">',
        'href' => admin_url(),
        'meta' => ['title' => get_bloginfo('name')],
    ]);

    if (is_admin()) {
        $bar->add_node([
            'id' => 'mozzy-visit-site',
            'title' => '<svg class="mozzy-visit-site-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><ellipse cx="12" cy="12" rx="4" ry="9"/><path d="M3 12h18"/></svg><span class="screen-reader-text">'.esc_html__('Visit site', 'mozzy-assistance').'</span>',
            'href' => home_url('/'),
            'meta' => ['title' => __('Visit site', 'mozzy-assistance')],
        ]);
    }
}, PHP_INT_MAX);

// Search is unnecessary in the branded frontend toolbar; leave dashboard search intact.
add_action('admin_bar_menu', function ($bar) {
    if (! is_admin() && mozzy_assistance_branding_enabled()) { $bar->remove_node('search'); }
}, PHP_INT_MAX);
