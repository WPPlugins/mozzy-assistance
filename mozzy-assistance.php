<?php
/**
 * Plugin Name: Geckada
 * Plugin URI: https://geckada.au/
 * Description: Monitor, back up and maintain WordPress websites with Geckada.
 * Version: 3.2.247
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Geckada
 * Author URI: https://geckada.au
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mozzy-assistance
 */
defined('ABSPATH') || exit;

define('MOZZY_ASSISTANCE_VERSION', '3.2.247');
define('MOZZY_ASSISTANCE_PLANS', 'W3sic2x1ZyI6ImZyZWUiLCJuYW1lIjoiRnJlZSIsIm1vbnRobHlfcHJpY2VfY2VudHMiOjAsIndvcmtzcGFjZV9saW1pdCI6MSwicHJvamVjdF9saW1pdCI6MTB9LHsic2x1ZyI6InN0dWRpbyIsIm5hbWUiOiJQcm8iLCJtb250aGx5X3ByaWNlX2NlbnRzIjo3MDAsIndvcmtzcGFjZV9saW1pdCI6NSwicHJvamVjdF9saW1pdCI6MjB9LHsic2x1ZyI6ImFnZW5jeSIsIm5hbWUiOiJBZ2VuY3kiLCJtb250aGx5X3ByaWNlX2NlbnRzIjoxMjAwLCJ3b3Jrc3BhY2VfbGltaXQiOjE1LCJwcm9qZWN0X2xpbWl0IjpudWxsfV0=');
define('MOZZY_ASSISTANCE_ENDPOINT', 'https://geckada.au/api/v1/assistance/events');
define('MOZZY_ASSISTANCE_CONNECT_URL', 'https://geckada.au/connect/wordpress');
define('MOZZY_ASSISTANCE_EXCHANGE_URL', 'https://geckada.au/api/v1/wordpress/pairings/exchange');
define('MOZZY_ASSISTANCE_FILE', __FILE__);
define('MOZZY_ASSISTANCE_DIR', plugin_dir_path(__FILE__));
define('MOZZY_ASSISTANCE_URL', plugin_dir_url(__FILE__));

require_once MOZZY_ASSISTANCE_DIR.'includes/access.php';
require_once MOZZY_ASSISTANCE_DIR.'includes/backup.php';
require_once MOZZY_ASSISTANCE_DIR.'includes/downloads.php';
require_once MOZZY_ASSISTANCE_DIR.'includes/inventory-wakeup.php';
require_once MOZZY_ASSISTANCE_DIR.'includes/support.php';
require_once MOZZY_ASSISTANCE_DIR.'includes/license.php';
require_once MOZZY_ASSISTANCE_DIR.'includes/branding.php';
require_once MOZZY_ASSISTANCE_DIR.'includes/tuner.php';

/** Preserve bookmarked and in-flight pairing URLs while exposing Geckada page slugs. */
function mozzy_assistance_canonical_admin_page($page)
{
    $pages = ['mozzy-assistance' => 'geckada'];
    foreach (['backups', 'restore', 'branding', 'tuner', 'access'] as $section) {
        $pages['mozzy-assistance-'.$section] = 'geckada-'.$section;
    }
    return $pages[$page] ?? $page;
}
function mozzy_assistance_redirect_legacy_admin_page()
{
    global $pagenow;
    if ($pagenow !== 'admin.php' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !isset($_GET['page']) || !is_string($_GET['page'])) return;
    $page = sanitize_key(wp_unslash($_GET['page']));
    $canonical = mozzy_assistance_canonical_admin_page($page);
    if ($canonical === $page) return;
    $parameters = wp_unslash($_GET);
    $parameters['page'] = $canonical;
    wp_safe_redirect(add_query_arg($parameters, admin_url('admin.php')));
    exit;
}
// WordPress checks registered-page access before admin_init on admin.php.
add_action('admin_menu', 'mozzy_assistance_redirect_legacy_admin_page', 0);
add_action('admin_init', 'mozzy_assistance_redirect_legacy_admin_page', 0);

function mozzy_assistance_enqueue_admin_assets($hook_suffix)
{
    wp_add_inline_style('common', '#adminmenu #toplevel_page_geckada .wp-menu-image img{width:20px;height:20px;object-fit:contain;}');

    if (current_user_can('mozzy_access_owner') && mozzy_assistance_is_enabled()) {
        wp_enqueue_script('heartbeat');
    }

    if (! in_array($hook_suffix, ['toplevel_page_geckada', 'geckada_page_geckada-backups', 'geckada_page_geckada-restore', 'mozzy_page_geckada-restore', 'mozzy_page_geckada-backups'], true)) {
        return;
    }

    wp_enqueue_style('mozzy-assistance-admin', MOZZY_ASSISTANCE_URL.'assets/admin.css', [], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_script('mozzy-assistance-admin', MOZZY_ASSISTANCE_URL.'assets/admin.js', [], MOZZY_ASSISTANCE_VERSION, true);
    wp_enqueue_script('mozzy-assistance-import', MOZZY_ASSISTANCE_URL.'assets/import.js', [], MOZZY_ASSISTANCE_VERSION.'-'.substr(hash_file('sha256', __DIR__.'/assets/import.js'), 0, 12), true);
}
add_action('admin_enqueue_scripts', 'mozzy_assistance_enqueue_admin_assets');

// Geckada's own screens retain its product palette, independently of custom Branding.
add_action('admin_enqueue_scripts', function ($hook_suffix) {
    if (! in_array($hook_suffix, ['toplevel_page_geckada', 'geckada_page_geckada-backups', 'geckada_page_geckada-restore', 'geckada_page_geckada-tuner', 'geckada_page_geckada-access', 'mozzy_page_geckada-restore', 'mozzy_page_geckada-backups', 'mozzy_page_geckada-tuner', 'mozzy_page_geckada-access'], true)) return;
    wp_enqueue_style('mozzy-assistance-admin', MOZZY_ASSISTANCE_URL.'assets/admin.css', [], MOZZY_ASSISTANCE_VERSION);
}, 1000);


// One confirmation system across all Geckada modules, including Branding.
add_action('admin_enqueue_scripts', function ($hook_suffix) {
    if (!in_array($hook_suffix, ['toplevel_page_geckada', 'geckada_page_geckada-backups', 'geckada_page_geckada-restore', 'geckada_page_geckada-branding', 'geckada_page_geckada-tuner', 'geckada_page_geckada-access'], true)) return;
    wp_enqueue_style('geckada-toast', MOZZY_ASSISTANCE_URL.'assets/toast.css', [], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_script('geckada-toast', MOZZY_ASSISTANCE_URL.'assets/toast.js', [], MOZZY_ASSISTANCE_VERSION, true);
});

// Queue command checks while an administrator is actively working in WordPress.
// The shared transient limits multiple open tabs to one request every 30 seconds.
add_filter('heartbeat_settings', function ($settings) {
    if (current_user_can('mozzy_access_owner') && mozzy_assistance_is_enabled()) {
        $settings['interval'] = 30;
    }

    return $settings;
});
add_filter('heartbeat_received', function ($response) {
    if (! current_user_can('mozzy_access_owner') || ! mozzy_assistance_is_enabled()
        || get_transient('mozzy_assistance_admin_command_check')) {
        return $response;
    }

    // Elementor and WordPress use this response for editor/session state. Remote
    // requests and any resulting inventory work belong in a separate cron worker.
    if (! wp_next_scheduled('mozzy_assistance_admin_command_check')) {
        $scheduled = wp_schedule_single_event(time() + 1, 'mozzy_assistance_admin_command_check');
        if ($scheduled) set_transient('mozzy_assistance_admin_command_check', 1, 30);
    }

    return $response;
});
add_action('mozzy_assistance_admin_command_check', 'mozzy_assistance_heartbeat');


function mozzy_assistance_settings()
{
    return wp_parse_args((array) get_option('mozzy_assistance_settings', []), [
        'token' => '',
        'connection_id' => '',
        'connection_name' => '',
        'project_name' => '',
        'project_url' => '',
        'enabled' => 'no',
    ]);
}

function mozzy_assistance_update_settings($values)
{
    $previous = mozzy_assistance_settings();
    if (isset($values['token']) && $values['token'] !== $previous['token']) {
        $values['license'] = [];
        mozzy_assistance_license_clear_cache();
        delete_option('mozzy_assistance_last_successful_upload');
        delete_option('mozzy_assistance_last_inventory_sync');
    }
    $settings = array_merge($previous, $values);

    if (get_option('mozzy_assistance_settings', null) === null) {
        add_option('mozzy_assistance_settings', $settings, '', 'no');
    } else {
        update_option('mozzy_assistance_settings', $settings, false);
    }
}

function mozzy_assistance_is_configured()
{
    $settings = mozzy_assistance_settings();

    return ! empty($settings['token']);
}

function mozzy_assistance_is_enabled()
{
    $settings = mozzy_assistance_settings();

    return mozzy_assistance_is_configured() && $settings['enabled'] === 'yes';
}

function mozzy_assistance_base64url($bytes)
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function mozzy_assistance_schedule_events()
{
    mozzy_assistance_backup_schedule();

    if (! mozzy_assistance_is_enabled()) {
        return;
    }

    if (! wp_next_scheduled('mozzy_assistance_heartbeat')) {
        wp_schedule_event(time() + 30, 'mozzy_five_minutes', 'mozzy_assistance_heartbeat');
    }

    if (! wp_next_scheduled('mozzy_assistance_inventory')) {
        wp_schedule_event(time() + 60, 'twicedaily', 'mozzy_assistance_inventory');
    }
}

function mozzy_assistance_clear_events()
{
    wp_clear_scheduled_hook('mozzy_assistance_admin_command_check');
    wp_clear_scheduled_hook('mozzy_assistance_cloud_report_source');
    wp_clear_scheduled_hook('mozzy_assistance_heartbeat');
    wp_clear_scheduled_hook('mozzy_assistance_inventory');
    wp_clear_scheduled_hook('mozzy_assistance_inventory_refresh');
    wp_clear_scheduled_hook('mozzy_assistance_backup_size_refresh');
    wp_clear_scheduled_hook('mozzy_assistance_protected_update_process');
    wp_clear_scheduled_hook('mozzy_assistance_recovery_process');
}

function mozzy_assistance_send($payload, $timeout = 4)
{
    if (mozzy_assistance_restore_connection_blocked()) return new WP_Error('mozzy_restore_connection_paused','Geckada stays paused until restoration is verified.');
    if (! mozzy_assistance_is_enabled() || ! function_exists('wp_remote_post')) {
        return new WP_Error('mozzy_disabled', 'Geckada is not connected or is paused.');
    }

    $settings = mozzy_assistance_settings();
    $payload['protocol_version'] = 1;
    $payload['site_url'] = home_url('/');
    $wordpress_environment = wp_get_environment_type();
    $payload['environment'] = in_array($wordpress_environment, ['production', 'staging', 'local'], true)
        ? $wordpress_environment
        : 'local';
    $payload['context'] = [
        'platform' => 'WordPress',
        'platform_version' => get_bloginfo('version'),
        'runtime_version' => PHP_VERSION,
        'connector_version' => MOZZY_ASSISTANCE_VERSION,
        'capabilities' => ['heartbeat', 'error_reporting', 'inventory', 'remote_inventory_sync', 'inventory_wakeup', 'scheduled_tasks', 'protected_maintenance', 'automatic_rollback', 'optional_update_backup'],
        'connection_id' => (string) $settings['connection_id'],
    ];

    $response = wp_remote_post(MOZZY_ASSISTANCE_ENDPOINT, [
        'headers' => [
            'Authorization' => 'Bearer '.$settings['token'],
            'Content-Type' => 'application/json',
            'User-Agent' => 'Geckada-Assistance/'.MOZZY_ASSISTANCE_VERSION,
            'X-Mozzy-Protocol-Version' => '1',
        ],
        'body' => wp_json_encode($payload),
        'timeout' => $timeout,
        'blocking' => true,
        'data_format' => 'body',
    ]);

    if (mozzy_assistance_response_ok($response, true)) {
        update_option('mozzy_assistance_last_successful_upload', time(), false);
        mozzy_assistance_apply_project_response($response);
    } elseif (function_exists('mozzy_assistance_license_check_failure')) {
        mozzy_assistance_license_check_failure($response);
    }

    return $response;
}

function mozzy_assistance_response_ok($response, $require_accepted = true)
{
    if (is_wp_error($response)) {
        return false;
    }

    $status = wp_remote_retrieve_response_code($response);

    $body = json_decode(wp_remote_retrieve_body($response), true);

    return $status >= 200 && $status < 300
        && is_array($body)
        && ($require_accepted ? isset($body['accepted']) && $body['accepted'] === true
            : ! array_key_exists('accepted', $body) || $body['accepted'] === true);
}

function mozzy_assistance_response_error($response)
{
    if (is_wp_error($response)) {
        $message = $response->get_error_message();
        // Classify transport errors without displaying URLs, credentials or response bodies.
        if (stripos($message, 'cURL error 28') !== false || stripos($message, 'timed out') !== false) {
            return 'The request timed out before Geckada confirmed receipt. Try again; if it repeats, check the host connection to Geckada.';
        }
        if (stripos($message, 'cURL error 6:') !== false || stripos($message, 'resolve host') !== false) {
            return 'DNS lookup failed. The host could not resolve the Geckada server address.';
        }
        if (preg_match('/cURL error (35|51|58|60|77):/i', $message) || stripos($message, 'certificate') !== false) {
            return 'The HTTPS connection failed during TLS or certificate verification. Check the host certificate configuration.';
        }
        if (stripos($message, 'cURL error 7:') !== false) {
            return 'The host could not connect to Geckada. Check outbound HTTPS access and firewall rules.';
        }
        if ($response->get_error_code() === 'mozzy_disabled') {
            return 'Monitoring is paused or no connector token is saved.';
        }

        return 'WordPress could not complete the request. Check the host HTTP transport logs for details.';
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if ($status >= 200 && $status < 300 && is_array($body) && isset($body['accepted']) && $body['accepted'] === false) {
        return isset($body['status']) && $body['status'] === 'paused'
            ? 'Geckada has paused this connection. Resume monitoring in Geckada and try again.'
            : 'Geckada responded but did not accept the upload.';
    }

    if ($status >= 200 && $status < 300 && (! is_array($body) || ! isset($body['accepted']))) {
        return 'The server returned an unexpected response without confirming receipt. A web page or proxy response is not a successful Geckada upload.';
    }

    $guidance = [
        401 => 'Geckada rejected the connector token. Reconnect this website.',
        403 => 'Access was denied. Check Geckada account access and firewall rules.',
        404 => 'The connector endpoint was not found. Check the configured Geckada address.',
        413 => 'The upload was too large for the server to accept.',
        422 => 'Geckada rejected the submitted data. Check the connector version and server validation logs.',
        429 => 'Too many requests. Wait a minute before trying again.',
    ];

    return 'HTTP '.$status.'. '.(isset($guidance[$status]) ? $guidance[$status]
        : ($status >= 500 ? 'The server returned an error. Check Geckada and proxy logs, then try again.'
            : 'Geckada did not confirm the upload. Check the server response in the host logs.'));
}

function mozzy_assistance_current_url()
{
    $site_host = wp_parse_url(home_url('/'), PHP_URL_HOST);
    $referer = wp_get_raw_referer();
    $referer_host = $referer ? wp_parse_url($referer, PHP_URL_HOST) : null;

    if (is_string($referer_host) && strtolower($referer_host) === strtolower((string) $site_host)) {
        return esc_url_raw($referer);
    }

    $request_uri = isset($_SERVER['REQUEST_URI'])
        ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']))
        : '/';
    $path = wp_parse_url($request_uri, PHP_URL_PATH);
    $query = wp_parse_url($request_uri, PHP_URL_QUERY);
    $relative_url = (is_string($path) && $path !== '' ? $path : '/').($query ? '?'.$query : '');

    return esc_url_raw(home_url($relative_url));
}

function mozzy_assistance_allowed_redirect_hosts($hosts)
{
    $mozzy_host = wp_parse_url(MOZZY_ASSISTANCE_CONNECT_URL, PHP_URL_HOST);

    if (is_string($mozzy_host) && $mozzy_host !== '') {
        $hosts[] = $mozzy_host;
    }
    $hosts[] = 'accounts.google.com';

    return array_values(array_unique($hosts));
}

add_filter('allowed_redirect_hosts', 'mozzy_assistance_allowed_redirect_hosts');

function mozzy_assistance_heartbeat($timeout = 4, $health_challenge = null)
{
    $started = microtime(true);

    $branding_sync = (array) get_option('mozzy_assistance_branding_sync', []);

    $response = mozzy_assistance_send([
        'event' => 'heartbeat',
        'connection_check' => $health_challenge !== null,
        'health_challenge' => $health_challenge,
        'response_ms' => max(1, (int) round((microtime(true) - $started) * 1000)),
        'branding_version' => (int) (! empty($branding_sync['error']) ? ($branding_sync['attempted_version'] ?? 0) : ($branding_sync['version'] ?? 0)),
        'branding_error' => (string) ($branding_sync['error'] ?? ''),
    ], $timeout);
    mozzy_assistance_backup_apply_control_response($response);
    mozzy_assistance_protected_update_apply_control_response($response);
    mozzy_assistance_inventory_apply_control_response($response);
    mozzy_assistance_branding_apply_control_response($response);

    return $response;
}

function mozzy_assistance_plugin_slug($plugin_file)
{
    $directory = dirname($plugin_file);

    return $directory === '.'
        ? sanitize_key(basename($plugin_file, '.php'))
        : sanitize_key($directory);
}

function mozzy_assistance_refresh_update_information()
{
    if (! function_exists('wp_update_plugins') || ! function_exists('wp_update_themes') || ! function_exists('wp_version_check')) {
        require_once ABSPATH.'wp-admin/includes/update.php';
    }

    // WordPress applies its own update-check timeouts, so scheduled inventory
    // syncs do not cause an upstream request every time they run.
    wp_update_plugins();
    wp_update_themes();
    wp_version_check();
}

function mozzy_assistance_update_version($update)
{
    $update = is_object($update) ? get_object_vars($update) : (array) $update;
    $version = isset($update['new_version']) ? $update['new_version'] : ($update['version'] ?? null);

    return is_scalar($version) && (string) $version !== ''
        ? sanitize_text_field((string) $version)
        : null;
}

function mozzy_assistance_inventory($command_id = null)
{
    if (! function_exists('get_plugins')) {
        require_once ABSPATH.'wp-admin/includes/plugin.php';
    }

    mozzy_assistance_refresh_update_information();

    $active_plugins = array_fill_keys((array) get_option('active_plugins', []), true);
    $network_plugins = is_multisite()
        ? array_fill_keys(array_keys((array) get_site_option('active_sitewide_plugins', [])), true)
        : [];
    $plugin_updates = get_site_transient('update_plugins');
    $available_plugin_updates = is_object($plugin_updates) && isset($plugin_updates->response)
        ? (array) $plugin_updates->response
        : [];
    $plugins = [];

    foreach (get_plugins() as $plugin_file => $plugin) {
        $plugins[] = [
            'name' => sanitize_text_field($plugin['Name'] ?: $plugin_file),
            'slug' => mozzy_assistance_plugin_slug($plugin_file),
            'version' => sanitize_text_field(isset($plugin['Version']) ? $plugin['Version'] : ''),
            'update_version' => isset($available_plugin_updates[$plugin_file])
                ? mozzy_assistance_update_version($available_plugin_updates[$plugin_file])
                : null,
            'active' => isset($active_plugins[$plugin_file]) || isset($network_plugins[$plugin_file]),
        ];
    }

    usort($plugins, function ($first, $second) {
        return strcmp($first['slug'], $second['slug']);
    });

    $theme = wp_get_theme();
    $theme_updates = get_site_transient('update_themes');
    $available_theme_updates = is_object($theme_updates) && isset($theme_updates->response)
        ? (array) $theme_updates->response
        : [];
    $theme_update = isset($available_theme_updates[$theme->get_stylesheet()])
        ? $available_theme_updates[$theme->get_stylesheet()]
        : null;
    $core_updates = get_site_transient('update_core');
    $wordpress_update_version = null;
    if (is_object($core_updates) && isset($core_updates->updates)) {
        foreach ((array) $core_updates->updates as $core_update) {
            $core_update = is_object($core_update) ? get_object_vars($core_update) : (array) $core_update;

            if (($core_update['response'] ?? null) === 'upgrade') {
                $wordpress_update_version = mozzy_assistance_update_version($core_update);
                break;
            }
        }
    }
    $response = mozzy_assistance_send([
        'event' => 'inventory',
        'inventory' => array_filter([
            'wordpress_version' => get_bloginfo('version'),
            'wordpress_update_version' => $wordpress_update_version,
            'php_version' => PHP_VERSION,
            'theme' => [
                'name' => sanitize_text_field($theme->get('Name') ?: $theme->get_stylesheet()),
                'slug' => sanitize_key($theme->get_stylesheet()),
                'version' => sanitize_text_field($theme->get('Version') ?: ''),
                'update_version' => $theme_update !== null ? mozzy_assistance_update_version($theme_update) : null,
            ],
            'plugins' => $plugins,
            'captured_at' => gmdate('c'),
            'command_id' => $command_id ? sanitize_text_field($command_id) : null,
        ], function ($value) {
            return $value !== null;
        }),
    ], 15);

    if (mozzy_assistance_response_ok($response)) {
        update_option('mozzy_assistance_last_inventory_sync', time(), false);
    }

    return $response;
}

function mozzy_assistance_apply_project_response($response)
{
    if (! mozzy_assistance_response_ok($response)) return;
    $payload = json_decode(wp_remote_retrieve_body($response), true);
    if (! is_array($payload)) return;
    if (($payload['status'] ?? '') === 'offline') {
        $last_check = (array) get_option('mozzy_assistance_connection_check', []);
        if (! empty($last_check['verified'])) {
            $last_check['verified'] = false;
            $last_check['reverse'] = false;
            $last_check['message'] = 'Geckada reports a health-check problem. Run Test connection to verify both directions again.';
            update_option('mozzy_assistance_connection_check', $last_check, false);
        }
    }
    if (function_exists('mozzy_assistance_license_apply')) mozzy_assistance_license_apply($payload);
    $details = isset($payload['project']) && is_array($payload['project']) ? $payload['project'] : [];
    $name = $details['name'] ?? $payload['project_name'] ?? null;
    $url = $details['url'] ?? $payload['project_url'] ?? null;
    $current = mozzy_assistance_settings();
    $changes = [];
    // A missing or empty response must not erase the last confirmed identity.
    if (is_string($name) && trim($name) !== '') $changes['project_name'] = sanitize_text_field($name);
    if (is_string($url) && trim($url) !== '') $changes['project_url'] = esc_url_raw($url, ['https', 'http']);
    if ($changes && array_intersect_key($current, $changes) !== $changes) mozzy_assistance_update_settings($changes);
}

function mozzy_assistance_inventory_apply_control_response($response)
{
    if (is_wp_error($response) || ! function_exists('wp_remote_retrieve_body')) {
        return;
    }

    $payload = json_decode(wp_remote_retrieve_body($response), true);
    $command = is_array($payload) && isset($payload['inventory_control']['command']) && is_array($payload['inventory_control']['command'])
        ? $payload['inventory_control']['command']
        : null;
    if (! $command || ($command['type'] ?? '') !== 'inventory_sync' || empty($command['id'])) {
        return;
    }

    $command_id = sanitize_text_field($command['id']);
    if (get_option('mozzy_assistance_last_inventory_command', '') === $command_id) {
        return;
    }

    // An atomic lock prevents the wake-up and a heartbeat scanning simultaneously.
    if (! mozzy_assistance_inventory_lock('scan', 120)) {
        return;
    }
    try {
        if (get_option('mozzy_assistance_last_inventory_command', '') === $command_id) {
            return;
        }
        $inventory_response = mozzy_assistance_inventory($command_id);
        if (mozzy_assistance_response_ok($inventory_response)) {
            update_option('mozzy_assistance_last_inventory_command', $command_id, false);
        }
    } finally {
        delete_option('mozzy_assistance_inventory_lock_scan');
    }
}

function mozzy_assistance_schedule_inventory_sync()
{
    if (mozzy_assistance_is_enabled() && ! wp_next_scheduled('mozzy_assistance_inventory_refresh')) {
        wp_schedule_single_event(time() + 15, 'mozzy_assistance_inventory_refresh');
    }
}

add_filter('cron_schedules', function ($schedules) {
    $schedules['mozzy_five_minutes'] = [
        'interval' => 300,
        'display' => 'Every five minutes for Geckada',
    ];

    return $schedules;
});

register_activation_hook(__FILE__, function () {
    if (! mozzy_assistance_is_configured() && defined('MOZZY_ASSISTANCE_TOKEN') && MOZZY_ASSISTANCE_TOKEN) {
        mozzy_assistance_update_settings([
            'token' => sanitize_text_field(MOZZY_ASSISTANCE_TOKEN),
            'connection_id' => defined('MOZZY_ASSISTANCE_CONNECTION_ID') ? (int) MOZZY_ASSISTANCE_CONNECTION_ID : '',
            'connection_name' => defined('MOZZY_ASSISTANCE_CONNECTION_NAME') ? sanitize_text_field(MOZZY_ASSISTANCE_CONNECTION_NAME) : 'Migrated connection',
            'enabled' => 'yes',
        ]);
    }

    mozzy_assistance_schedule_events();
});

register_deactivation_hook(__FILE__, 'mozzy_assistance_clear_events');

add_action('mozzy_assistance_heartbeat', 'mozzy_assistance_heartbeat');
add_action('mozzy_assistance_inventory', 'mozzy_assistance_inventory');
add_action('mozzy_assistance_inventory_refresh', 'mozzy_assistance_inventory');

add_action('upgrader_process_complete', function ($upgrader, $options) {
    if (isset($options['type']) && in_array($options['type'], ['plugin', 'theme', 'core'], true)) {
        mozzy_assistance_schedule_inventory_sync();
    }
}, 10, 2);
add_action('activated_plugin', 'mozzy_assistance_schedule_inventory_sync');
add_action('deactivated_plugin', 'mozzy_assistance_schedule_inventory_sync');
add_action('switch_theme', 'mozzy_assistance_schedule_inventory_sync');
add_action('_core_updated_successfully', 'mozzy_assistance_schedule_inventory_sync');

function mozzy_assistance_admin_url($parameters = [])
{
    return add_query_arg($parameters, admin_url('admin.php?page=geckada'));
}

function mozzy_assistance_backup_admin_url($parameters = [])
{
    return add_query_arg($parameters, admin_url('admin.php?page=geckada-backups'));
}

function mozzy_assistance_set_notice($type, $message)
{
    set_transient('mozzy_assistance_notice_'.get_current_user_id(), [
        'type' => sanitize_key($type),
        'message' => sanitize_text_field($message),
    ], 120);
}

function mozzy_assistance_redirect_to_settings()
{
    wp_safe_redirect(mozzy_assistance_admin_url());
    exit;
}

add_action('admin_post_mozzy_assistance_connect', function () {
    if (! current_user_can('mozzy_access_owner')) {
        wp_die(esc_html__('You are not allowed to connect this website.', 'mozzy-assistance'));
    }

    if (mozzy_assistance_restore_connection_blocked()) wp_die('Verify the restored website before reconnecting Geckada.');
    check_admin_referer('mozzy_assistance_connect');

    try {
        $verifier = mozzy_assistance_base64url(random_bytes(48));
        $state = mozzy_assistance_base64url(random_bytes(32));
    } catch (Exception $exception) {
        mozzy_assistance_set_notice('error', 'WordPress could not start a secure connection. Please try again.');
        mozzy_assistance_redirect_to_settings();
    }

    set_transient('mozzy_assistance_pairing_'.$state, ['verifier' => $verifier], 10 * MINUTE_IN_SECONDS);
    $connect_url = add_query_arg([
        'site_url' => home_url('/'),
        'site_name' => get_bloginfo('name'),
        'redirect_uri' => mozzy_assistance_admin_url(),
        'state' => $state,
        'code_challenge' => mozzy_assistance_base64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ], MOZZY_ASSISTANCE_CONNECT_URL);

    wp_safe_redirect(esc_url_raw($connect_url));
    exit;
});

// OAuth uses an expiring, single-use random state value tied to the current administrator.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
add_action('admin_init', function () {
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

    if (! current_user_can('mozzy_access_owner') || $page !== 'geckada') {
        return;
    }

    if (isset($_GET['error'], $_GET['state'])) {
        $state = sanitize_text_field(wp_unslash($_GET['state']));
        delete_transient('mozzy_assistance_pairing_'.$state);
        mozzy_assistance_set_notice('warning', 'Geckada connection was cancelled. No credentials were saved.');
        mozzy_assistance_redirect_to_settings();
    }

    if (mozzy_assistance_restore_connection_blocked()) return;
    if (! isset($_GET['code'], $_GET['state'])) {
        return;
    }

    $code = sanitize_text_field(wp_unslash($_GET['code']));
    $state = sanitize_text_field(wp_unslash($_GET['state']));
    $pairing = get_transient('mozzy_assistance_pairing_'.$state);

    if (! is_array($pairing) || empty($pairing['verifier'])) {
        mozzy_assistance_set_notice('error', 'This connection attempt expired or did not start on this WordPress website.');
        mozzy_assistance_redirect_to_settings();
    }

    $response = wp_remote_post(MOZZY_ASSISTANCE_EXCHANGE_URL, [
        'headers' => ['Accept' => 'application/json'],
        'body' => [
            'code' => $code,
            'code_verifier' => $pairing['verifier'],
        ],
        'timeout' => 12,
    ]);
    delete_transient('mozzy_assistance_pairing_'.$state);

    if (is_wp_error($response) || ! mozzy_assistance_response_ok($response, false)) {
        mozzy_assistance_set_notice('error', 'WordPress could not finish the secure exchange with Geckada. Start the connection again.');
        mozzy_assistance_redirect_to_settings();
    }

    $payload = json_decode(wp_remote_retrieve_body($response), true);

    if (! is_array($payload) || empty($payload['token']) || empty($payload['connection_id'])) {
        mozzy_assistance_set_notice('error', 'Geckada returned an incomplete connection. Start the connection again.');
        mozzy_assistance_redirect_to_settings();
    }

    delete_option('mozzy_assistance_connection_check');
    mozzy_assistance_update_settings([
        'token' => sanitize_text_field($payload['token']),
        'connection_id' => absint($payload['connection_id']),
        'connection_name' => sanitize_text_field(isset($payload['connection_name']) ? $payload['connection_name'] : ''),
        'project_name' => sanitize_text_field($payload['project']['name'] ?? $payload['project_name'] ?? ''),
        'project_url' => esc_url_raw($payload['project']['url'] ?? '', ['https', 'http']),
        'enabled' => 'yes',
    ]);
    mozzy_assistance_license_apply($payload);
    mozzy_assistance_schedule_events();
    $response = mozzy_assistance_heartbeat(15);
    mozzy_assistance_set_notice(
        mozzy_assistance_response_ok($response) ? 'success' : 'error',
        mozzy_assistance_response_ok($response)
            ? 'Connection saved. Run Test connection to verify both directions.'
            : 'Connection saved, but the connection test failed. '.mozzy_assistance_response_error($response),
    );
    mozzy_assistance_redirect_to_settings();
});
// phpcs:enable WordPress.Security.NonceVerification.Recommended

add_action('admin_post_mozzy_assistance_manual_connect', function () {
    if (! current_user_can('mozzy_access_owner')) {
        wp_die(esc_html__('You are not allowed to connect this website.', 'mozzy-assistance'));
    }

    if (mozzy_assistance_restore_connection_blocked()) wp_die('Verify the restored website before reconnecting Geckada.');
    check_admin_referer('mozzy_assistance_manual_connect');
    $token = isset($_POST['connector_token']) ? sanitize_text_field(wp_unslash($_POST['connector_token'])) : '';

    if (strpos($token, 'mz_live_') !== 0 || strlen($token) > 100) {
        mozzy_assistance_set_notice('error', 'Enter a valid Geckada connector token.');
        mozzy_assistance_redirect_to_settings();
    }

    delete_option('mozzy_assistance_connection_check');
    mozzy_assistance_update_settings([
        'token' => $token,
        'connection_id' => '',
        'connection_name' => 'Manual connection',
        'project_name' => '',
        'project_url' => '',
        'enabled' => 'yes',
    ]);
    mozzy_assistance_schedule_events();
    $response = mozzy_assistance_heartbeat(15);
    mozzy_assistance_set_notice(
        mozzy_assistance_response_ok($response) ? 'success' : 'error',
        mozzy_assistance_response_ok($response)
            ? 'Geckada received the heartbeat. Run Test connection to verify the return connection.'
            : 'The token was saved, but the connection test failed. '.mozzy_assistance_response_error($response),
    );
    mozzy_assistance_redirect_to_settings();
});

add_action('admin_post_mozzy_assistance_action', function () {
    if (! current_user_can('mozzy_access_owner')) {
        wp_die(esc_html__('You are not allowed to manage this connection.', 'mozzy-assistance'));
    }

    check_admin_referer('mozzy_assistance_action');
    $action = isset($_POST['mozzy_action']) ? sanitize_key(wp_unslash($_POST['mozzy_action'])) : '';

    if ($action === 'disconnect') {
        mozzy_assistance_clear_events();
        mozzy_assistance_license_clear_cache();
        delete_option('mozzy_assistance_settings');
        delete_option('mozzy_assistance_connection_check');
        delete_option('mozzy_assistance_last_successful_upload');
        delete_option('mozzy_assistance_last_inventory_sync');
        mozzy_assistance_set_notice('success', 'Geckada credentials were removed from this WordPress website.');
    } elseif ($action === 'toggle') {
        $enabled = mozzy_assistance_is_enabled();
        mozzy_assistance_update_settings(['enabled' => $enabled ? 'no' : 'yes']);
        $enabled ? mozzy_assistance_clear_events() : mozzy_assistance_schedule_events();
        mozzy_assistance_set_notice('success', $enabled ? 'Geckada monitoring is paused.' : 'Geckada monitoring resumed.');
    } elseif ($action === 'inventory') {
        $response = mozzy_assistance_inventory();
        mozzy_assistance_set_notice(
            mozzy_assistance_response_ok($response) ? 'success' : 'error',
            mozzy_assistance_response_ok($response)
                ? 'Software inventory synced with Geckada.'
                : 'Software inventory sync failed. '.mozzy_assistance_response_error($response),
        );
    } else {
        $challenge = wp_generate_password(32, false, false);
        $response = mozzy_assistance_heartbeat(30, $challenge);
        $outbound_ok = mozzy_assistance_response_ok($response, true);
        $payload = $outbound_ok ? json_decode(wp_remote_retrieve_body($response), true) : [];
        $check = isset($payload['connection_check']) && is_array($payload['connection_check']) ? $payload['connection_check'] : [];
        $reverse_ok = isset($check['healthy'], $check['challenge']) && $check['healthy'] === true
            && is_string($check['challenge']) && hash_equals($challenge, $check['challenge']);
        $inventory_ok = $outbound_ok && mozzy_assistance_response_ok(mozzy_assistance_inventory(), true);
        $verified = $outbound_ok && $reverse_ok && $inventory_ok;
        $message = ! $outbound_ok ? 'WordPress could not confirm delivery to Geckada. '.mozzy_assistance_response_error($response)
            : (! $reverse_ok ? 'WordPress can send to Geckada, but Geckada could not verify the return connection. '.(empty($check) ? 'The Geckada server has not returned a fresh reverse-check result. Full connection is unverified.' : sanitize_text_field($check['message'] ?? 'Check the public WordPress REST endpoint, firewall, and caching rules.'))
                : (! $inventory_ok ? 'Both connection directions passed, but site details could not be synced. Try Test connection again.' : 'Connection verified in both directions. Site details synced with Geckada.'));
        update_option('mozzy_assistance_connection_check', ['verified' => $verified, 'outbound' => $outbound_ok, 'reverse' => $reverse_ok, 'inventory' => $inventory_ok, 'checked_at' => time(), 'message' => $message], false);
        mozzy_assistance_set_notice($verified ? 'success' : ($outbound_ok ? 'warning' : 'error'), $message);
    }

    mozzy_assistance_redirect_to_settings();
});

add_action('rest_api_init', function () {
    register_rest_route('mozzy/v1', '/health', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => function ($request) {
            global $wpdb;

            // A live database probe is the purpose of this public health endpoint.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $database_ok = $wpdb->get_var('SELECT 1') === '1';
            $healthy = mozzy_assistance_is_enabled() && $database_ok;

            return new WP_REST_Response([
                'healthy' => $healthy,
                'service' => 'wordpress',
                'connector' => MOZZY_ASSISTANCE_VERSION,
                'challenge' => substr(sanitize_text_field($request->get_header('X-Mozzy-Health-Challenge')), 0, 32),
            ], $healthy ? 200 : 503);
        },
    ]);
});

add_action('wp_mail_failed', function ($error) {
    mozzy_assistance_send([
        'event' => 'application_error',
        'title' => 'WordPress could not send email',
        'message' => sanitize_text_field($error->get_error_message()),
        'severity' => 'medium',
        'fingerprint' => 'wordpress-mail-'.$error->get_error_code(),
        'url' => mozzy_assistance_current_url(),
    ]);
});

add_action('action_scheduler_failed_action', function ($action_id, $exception) {
    mozzy_assistance_send([
        'event' => 'application_error',
        'title' => 'A WordPress scheduled task failed',
        'message' => sanitize_text_field($exception->getMessage()),
        'exception' => get_class($exception),
        'severity' => 'high',
        'fingerprint' => 'wordpress-scheduled-action-'.sha1(get_class($exception).'|'.$exception->getMessage()),
    ]);
}, 10, 2);

register_shutdown_function(function () {
    $error = error_get_last();
    $fatal_types = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];

    if ($error && in_array($error['type'], $fatal_types, true)) {
        mozzy_assistance_send([
            'event' => 'php_error',
            'title' => 'WordPress encountered a fatal PHP error',
            'message' => sanitize_text_field($error['message']),
            'file' => wp_normalize_path($error['file']),
            'line' => (int) $error['line'],
            'severity' => 'critical',
            'fingerprint' => 'wordpress-fatal-'.sha1($error['file'].'|'.$error['line'].'|'.$error['message']),
            'url' => mozzy_assistance_current_url(),
        ]);

        return;
    }

    global $wpdb;

    if (! empty($wpdb->last_error)) {
        mozzy_assistance_send([
            'event' => 'database_error',
            'title' => 'WordPress reported a database error',
            'message' => substr(sanitize_text_field($wpdb->last_error), 0, 2000),
            'severity' => 'critical',
            'fingerprint' => 'wordpress-database-'.sha1($wpdb->last_error),
        ]);
    }
});

function mozzy_assistance_admin_menu_icon()
{
    return MOZZY_ASSISTANCE_URL.'assets/geckada-white-logo.webp';
}

add_action('admin_menu', function () {
    add_menu_page(
        'Geckada',
        'Geckada',
        'mozzy_access_menu',
        'geckada',
        'mozzy_assistance_render_admin_page',
        mozzy_assistance_admin_menu_icon(),
        58
    );
    add_submenu_page(
        'geckada',
        'Geckada Overview',
        'Overview',
        'mozzy_access_overview',
        'geckada',
        'mozzy_assistance_render_admin_page'
    );
    add_submenu_page(
        'geckada',
        'Geckada Backups',
        'Backups',
        'mozzy_access_backups',
        'geckada-backups',
        'mozzy_assistance_render_backup_page'
    );
    add_submenu_page('geckada', 'Geckada Restore & Migrate', 'Restore & Migrate', 'mozzy_access_restore', 'geckada-restore', 'mozzy_assistance_render_restore_page', 2);
});

// Normalise the legacy display name in WordPress's generated browser title.
add_filter('admin_title', function ($admin_title) {
    global $plugin_page;
    $page = mozzy_assistance_canonical_admin_page((string) $plugin_page);
    if (in_array($page, ['geckada', 'geckada-backups', 'geckada-restore', 'geckada-branding', 'geckada-tuner', 'geckada-access'], true)) {
        return str_replace('Mozzy Assistance', 'Geckada', $admin_title);
    }

    return $admin_title;
});

add_filter('plugin_action_links_'.plugin_basename(__FILE__), function ($links) {
    if (!mozzy_assistance_access_allowed()) return $links;
    array_unshift($links, '<a href="'.esc_url(mozzy_assistance_admin_url()).'">'.esc_html__('Settings', 'mozzy-assistance').'</a>');

    return $links;
});

function mozzy_assistance_render_admin_page()
{
    mozzy_assistance_render_admin_screen('overview');
}

function mozzy_assistance_render_backup_page()
{
    mozzy_assistance_render_admin_screen('backups');
}

function mozzy_assistance_render_admin_screen($screen)
{
    if (! mozzy_assistance_access_allowed($screen === 'backups' ? 'backups' : 'overview')) {
        return;
    }

    $settings = mozzy_assistance_settings();
    $configured = mozzy_assistance_is_configured();
    $enabled = mozzy_assistance_is_enabled();
    $last_successful_upload = (int) get_option('mozzy_assistance_last_successful_upload', 0);
    $last_inventory_sync = (int) get_option('mozzy_assistance_last_inventory_sync', 0);
    $connection_check = (array) get_option('mozzy_assistance_connection_check', []);
    $connection_verified = ! empty($connection_check['verified']) && time() - (int) ($connection_check['checked_at'] ?? 0) < 15 * MINUTE_IN_SECONDS;
    $connection_label = ! $enabled ? '● Paused' : ($connection_verified ? '● Connection verified' : (empty($connection_check) ? '○ Connection not verified' : '● Verification needed'));
    $notice = get_transient('mozzy_assistance_notice_'.get_current_user_id());
    delete_transient('mozzy_assistance_notice_'.get_current_user_id());
    if ($screen === 'overview' && ! $configured && mozzy_assistance_access_allowed('owner')) {
        ?>
        <div class="wrap mozzy-assistance-admin mozzy-welcome-admin">
            <?php if ($screen === 'overview') { ?><h1 class="screen-reader-text">Geckada</h1><?php } ?>
            <hr class="wp-header-end">
            <section class="mozzy-welcome" aria-label="Connect to Geckada">


                <div class="mozzy-welcome-content" data-water-obstacle>
                    <?php if (is_array($notice)) { ?>
                        <div class="mozzy-assistance-notice <?php echo $notice['type'] === 'success' ? 'is-success' : ($notice['type'] === 'warning' ? 'is-warning' : 'is-error'); ?>" role="<?php echo $notice['type'] === 'error' ? 'alert' : 'status'; ?>" data-mozzy-notice><?php echo esc_html($notice['message']); ?></div>
                    <?php } ?>
                    <div class="mozzy-welcome-brand">
                        <img class="mozzy-welcome-logo" src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/geckada.webp'); ?>" alt="Geckada" width="128" height="115">
                    </div>
                    <h2>One place to look after your websites</h2>
                    <p class="mozzy-welcome-intro">Monitor WordPress health, back up your websites, and manage updates from one place. Start free, or support the Geckada project with Pro or Agency.</p>
                    <div class="mozzy-plan-grid" aria-label="Geckada plans">
                    <?php foreach ((array) json_decode(base64_decode(MOZZY_ASSISTANCE_PLANS), true) as $plan) {
                        if (!is_array($plan) || !in_array($plan['slug'] ?? '', ['free', 'studio', 'pro', 'agency'], true)) continue;
                        $tier = $plan['slug'] === 'studio' ? 'pro' : $plan['slug'];
                        $name = $tier === 'pro' ? 'Pro' : $plan['name'];
                        $price = (int) $plan['monthly_price_cents'] / 100;
                        $descriptions = ['free' => 'A useful start for your own websites.', 'pro' => 'Make WordPress your own, with room to grow.', 'agency' => 'More capacity for teams and client work.'];
                        ?>
                        <article class="mozzy-plan-card<?php echo $tier === 'pro' ? ' is-featured' : ''; ?>" aria-labelledby="mozzy-plan-<?php echo esc_attr($tier); ?>">
                            <p class="mozzy-plan-kicker"><?php echo $tier === 'free' ? 'Get started' : ($tier === 'pro' ? 'Recommended' : 'Scale up'); ?></p>
                            <h3 id="mozzy-plan-<?php echo esc_attr($tier); ?>"><?php echo esc_html($name); ?></h3>
                            <p class="mozzy-plan-description"><?php echo esc_html($descriptions[$tier]); ?></p>
                            <div class="mozzy-plan-price"><span>AUD</span> <strong>$<?php echo esc_html(number_format($price, (int) $plan['monthly_price_cents'] % 100 === 0 ? 0 : 2)); ?></strong><span> / month</span></div>
                            <p class="mozzy-plan-billing"><?php echo $tier === 'free' ? 'Free to get started' : 'Billed monthly · yearly option in Geckada<br>Cancel your subscription anytime in Geckada.'; ?></p>
                            <ul>
                                <li><?php echo (int) $plan['workspace_limit']; ?> <?php echo (int) $plan['workspace_limit'] === 1 ? 'workspace' : 'workspaces'; ?></li>
                                <li><?php echo $plan['project_limit'] === null ? 'Unlimited projects per workspace' : esc_html((string) $plan['project_limit']).' projects per workspace'; ?></li>
                                <?php if ($tier === 'free') { ?>
                                    <li>WordPress health monitoring</li><li>Local and cloud backups</li><li>Plugin, theme &amp; core update management</li>
                                <?php } else { ?>
                                    <li>Everything in Free</li><li>Custom admin &amp; login branding</li><li>Site Tuner &amp; administrator access controls</li>
                                <?php } ?>
                            </ul>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="mozzy_assistance_connect">
                                <?php wp_nonce_field('mozzy_assistance_connect'); ?>
                                <button class="button <?php echo $tier === 'pro' ? 'button-primary' : 'button-secondary'; ?>" type="submit" aria-label="<?php echo esc_attr('Connect to Geckada — '.$name); ?>">Connect to Geckada</button>
                            </form>
                        </article>
                    <?php } ?>
                    </div>
                    <p class="mozzy-assistance-connect-help">Already a member? Connect with your existing account. Your account’s current plan applies; you can choose or change plans in Geckada.</p>
                </div>
            </section>
        </div>
        <?php
        return;
    }
    ?>
    <div class="wrap mozzy-assistance-admin<?php echo $screen === 'overview' ? ' mozzy-connected-scene' : ' mozzy-backups-scene'; ?>"<?php if ($screen === 'overview') { ?><?php } ?>>
        <?php if ($screen === 'overview') { ?>


        <?php } ?>

        <?php if ($screen === 'overview') { ?><h1 class="screen-reader-text">Geckada</h1><?php } ?>
        <hr class="wp-header-end">

        <div class="mozzy-assistance-shell"<?php if ($screen === 'overview') { ?> data-water-obstacle<?php } ?>>
            <?php
            $header_job = $screen === 'backups' ? mozzy_assistance_backup_job() : null;
            $show_backup_progress = $screen === 'backups' && $header_job;
            if ($show_backup_progress) {
                $header_settings = mozzy_assistance_backup_settings();
                $header_providers = (array) mozzy_assistance_backup_providers();
                $header_destination = $header_settings['default_destination'];
                $header_destination_label = $header_destination === 'local' ? 'Local Storage' : ($header_providers[$header_destination]['label'] ?? '');
                if ($header_destination_label === '') {
                    $header_labels = array_map(function ($provider) { return $provider['label']; }, array_filter($header_providers, function ($provider) { return !empty($provider['connected']); }));
                    $header_destination_label = $header_labels ? implode(', ', $header_labels) : 'Local Storage';
                }
            }
            ?>
            <?php if ($screen !== 'overview') { ?>
            <header class="mozzy-assistance-hero">
                <div class="mozzy-assistance-brand">
                    <span class="mozzy-assistance-mark" aria-hidden="true"><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/geckada-icon.webp'); ?>" alt="" width="36" height="36"></span>
                    <div><span class="mozzy-backups-brand-label">Geckada</span><h1 class="mozzy-assistance-title"><?php echo $show_backup_progress ? 'Backup progress' : 'Backups'; ?></h1></div>
                </div>
                <?php if ($show_backup_progress) { ?>
                    <div class="mozzy-header-progress-pills"><span class="mozzy-header-destination" aria-label="Backup destination"><?php echo esc_html($header_destination_label); ?></span><span class="mozzy-header-progress-state" data-progress-state role="status">In progress</span></div>
                    <?php mozzy_assistance_backup_header_progress(); ?>
                <?php } else { ?>
                <div class="mozzy-assistance-status <?php echo $enabled ? 'is-enabled' : 'is-disabled'; ?>"><?php echo $enabled ? '● Monitoring enabled' : ($configured ? '● Paused' : '○ Not connected'); ?></div>
                <p class="mozzy-assistance-intro"><?php echo $screen === 'backups'
                    ? 'Create, protect, store, recover, and verify website backups independently from Geckada monitoring.'
                    : 'Connect this website to your Geckada account to remotely monitor WordPress health, manage plugin, theme and core updates, and check supported errors.'; ?></p>
                <?php } ?>
            </header>
            <?php } ?>

            <div class="mozzy-assistance-body">
                <?php if (is_array($notice)) { ?>
                    <div class="mozzy-assistance-notice <?php echo $notice['type'] === 'success' ? 'is-success' : ($notice['type'] === 'warning' ? 'is-warning' : 'is-error'); ?>" role="<?php echo $notice['type'] === 'error' ? 'alert' : 'status'; ?>" data-mozzy-notice><?php echo esc_html($notice['message']); ?></div>
                <?php } ?>

                <?php if ($screen === 'overview' && ! $configured && mozzy_assistance_access_allowed('owner')) { ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="mozzy_assistance_connect">
                        <?php wp_nonce_field('mozzy_assistance_connect'); ?>
                        <button class="button button-primary" type="submit">Connect to Geckada</button>
                    </form>
                    <p class="mozzy-assistance-connect-help">Sign in to Geckada, choose a project, and approve the connection to get started.</p>
                <?php } elseif ($screen === 'overview') { ?>
                    <?php

                    $overview_history = (array) get_option('mozzy_assistance_backup_history', []);
                    $last_backup_at = 0;
                    foreach ($overview_history as $entry) { $last_backup_at = max($last_backup_at, (int) ($entry['created_at'] ?? 0)); }
                    $next_backup_at = wp_next_scheduled('mozzy_assistance_backup');
                    $managed_backup_at = wp_next_scheduled('mozzy_assistance_managed_backup');
                    if ($managed_backup_at && (! $next_backup_at || $managed_backup_at < $next_backup_at)) { $next_backup_at = $managed_backup_at; }
                    ?>
                    <div class="mozzy-overview-grid"><section class="mozzy-overview-main"><header class="mozzy-overview-card-heading"><div class="mozzy-overview-card-brand mozzy-tool-brand-heading"><span class="mozzy-assistance-mark" aria-hidden="true"><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/geckada-icon.webp'); ?>" alt="" width="36" height="36"></span><div><span class="mozzy-backups-brand-label">Geckada</span><h2>Overview</h2></div></div><span class="mozzy-assistance-status <?php echo $enabled && $connection_verified ? 'is-enabled' : 'is-disabled'; ?>"><?php echo esc_html($connection_label); ?></span></header><section class="mozzy-project-identity" aria-label="Geckada project"><span>Geckada project</span><strong><?php if (! empty($settings['project_url'])) { ?><a href="<?php echo esc_url($settings['project_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($settings['project_name'] ?: 'Open project'); ?> <span aria-hidden="true">↗</span></a><?php } else { echo esc_html($settings['project_name'] ?: 'Waiting for project details'); } ?></strong></section>
                    <?php mozzy_assistance_license_render(); ?>
                    <div class="mozzy-sync-pills"><span><strong>Last sync</strong> <?php echo $last_inventory_sync ? esc_html(wp_date('j ', $last_inventory_sync).strtoupper(wp_date('M', $last_inventory_sync)).wp_date(', g:i a', $last_inventory_sync)) : 'Not yet synced'; ?></span><span><strong>Last report</strong> <?php echo $last_successful_upload ? esc_html(wp_date('j ', $last_successful_upload).strtoupper(wp_date('M', $last_successful_upload)).wp_date(', g:i a', $last_successful_upload)) : 'Not yet sent'; ?></span><a class="mozzy-dashboard-link" href="<?php echo esc_url($settings['project_url'] ?: preg_replace('#^(https?://[^/]+).*$#', '$1/login', MOZZY_ASSISTANCE_CONNECT_URL)); ?>" target="_blank" rel="noopener noreferrer">Geckada dashboard <span aria-hidden="true">↗</span></a></div>
                    <?php if ($enabled) { ?><p class="mozzy-assistance-help" role="status"><?php echo esc_html(empty($connection_check) ? 'Monitoring is enabled, but both connection directions have not been verified. Run Test connection.' : ($connection_verified ? $connection_check['message'] : ($connection_check['verified'] ? 'The previous verification has expired. Run Test connection for a fresh result.' : $connection_check['message']))); ?></p><?php } ?>
                    <?php if ($enabled && $last_inventory_sync && time() - $last_inventory_sync > DAY_IN_SECONDS) { ?><p class="mozzy-overview-sync-warning" role="status"><strong>Inventory may be out of date.</strong> No inventory sync has completed in over 24 hours. Use “Test connection” to sync site details and request a fresh check.</p><?php } ?>
                    
                                        
                    <div class="mozzy-assistance-actions">
                        <?php foreach ((mozzy_assistance_access_allowed('owner') ? ['test' => 'Test connection', 'toggle' => ($enabled ? 'Pause connection' : 'Resume connection'), 'disconnect' => 'Disconnect'] : []) as $action => $label) { ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="mozzy_assistance_action">
                                <input type="hidden" name="mozzy_action" value="<?php echo esc_attr($action); ?>">
                                <?php wp_nonce_field('mozzy_assistance_action'); ?>
                                <button class="button <?php echo $action === 'test' ? 'button-primary' : ($action === 'disconnect' ? 'button-secondary mozzy-overview-disconnect' : 'button-secondary'); ?>" type="submit" <?php if ($action !== 'test') { ?>aria-label="<?php echo esc_attr($label); ?>" data-action-tooltip="<?php echo esc_attr($label); ?>"<?php } ?> <?php disabled(! $enabled && $action === 'test'); ?>><?php if ($action === 'test') { echo esc_html($label); } else { ?><svg class="mozzy-overview-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?php if ($action === 'toggle') { if ($enabled) { ?><path d="M8 5v14M16 5v14"/><?php } else { ?><path d="m8 4 12 8-12 8Z"/><?php } } else { ?><path d="M9 5H4v14h5M10 12h11m-4-4 4 4-4 4"/><?php } ?></svg><span class="screen-reader-text"><?php echo esc_html($label); ?></span><?php } ?></button>
                            </form>
                        <?php } ?>
                    </div>
<details name="mozzy-overview-details" class="mozzy-overview-privacy"><summary>What data does Geckada share?</summary><section class="mozzy-assistance-privacy"><ul class="mozzy-privacy-list">
                        <li><strong>Site details</strong><span>Heartbeats, WordPress and PHP versions, theme and plugin versions, and active plugin status.</span></li>
                        <li><strong>Backups</strong><span>Progress and destination labels. Backup archives stay out of monitoring reports.</span></li>
                        <li><strong>Errors</strong><span>Supported fatal errors, file locations, affected URLs, database failures, failed emails and scheduled-task failures.</span></li>
                        <li><strong>Stays private</strong><span>Geckada does not send passwords, cookies, form contents, database records, users, visitor IP addresses, backup archives, object-storage credentials or recovery keys.</span></li>
                        <li><strong>Google Drive</strong><span>With easy connection, Geckada securely manages Google authorization and stores your selected destination.</span></li>
                    </ul></section></details>
                    <details name="mozzy-overview-details" class="mozzy-overview-privacy mozzy-php-accordion" open><summary>PHP requirements</summary><div class="mozzy-php-content">
                        <table><thead><tr><th>Setting</th><th>Current</th><th>Recommended</th></tr></thead><tbody>
                        <tr><th>PHP version</th><td><?php echo esc_html(PHP_VERSION); ?></td><td>8.4 or newer, with compatible plugins</td></tr>
                        <tr><th>Memory limit</th><td><?php echo esc_html(ini_get('memory_limit')); ?></td><td>512M for larger sites</td></tr>
                        <tr><th>Execution time</th><td><?php echo (int) ini_get('max_execution_time') === 0 ? 'Unlimited' : esc_html(ini_get('max_execution_time')).' seconds'; ?></td><td>60 seconds</td></tr>
                        <tr><th>ZIP</th><td><?php echo class_exists('ZipArchive') ? 'Native ZIP' : (mozzy_assistance_zip_available() ? 'PclZip fallback' : 'Missing'); ?></td><td>Native ZIP preferred; WordPress PclZip used automatically when available</td></tr>
                        <tr><th>Sodium</th><td><?php echo mozzy_assistance_encryption_available() ? 'Available' : 'Missing'; ?></td><td>Required for encryption</td></tr>
                        <tr><th>cURL</th><td><?php echo extension_loaded('curl') ? 'Available' : 'Missing'; ?></td><td>Recommended for remote transfers</td></tr>
                        <tr><th>OPcache</th><td><?php echo function_exists('opcache_get_status') && opcache_get_status(false) !== false ? 'Enabled' : 'Disabled or unavailable'; ?></td><td>Enabled</td></tr>
                        </tbody></table><p class="mozzy-overview-note">The plugin’s minimum PHP version is 7.4. Ask your host to adjust server settings. Backups run in short batches; increasing limits alone does not speed up disk scans.</p>
                    </div></details>
                    <p class="mozzy-overview-version">Geckada v<?php echo esc_html(MOZZY_ASSISTANCE_VERSION); ?></p>
                    </section>
                    <aside class="mozzy-overview-side" aria-label="Resources">
                        <?php mozzy_assistance_license_branding_promotion(); ?>
                        <section class="mozzy-overview-resource"><span class="mozzy-overview-eyebrow">BACKUPS</span><h2>Backup activity</h2><dl class="mozzy-backup-summary"><div><dt>Last completed</dt><dd><?php echo $last_backup_at ? esc_html(wp_date('j M Y, g:i a', $last_backup_at)) : 'No completed backups'; ?></dd></div><div><dt>Next scheduled</dt><dd><?php echo $next_backup_at ? esc_html(wp_date('j M Y, g:i a', $next_backup_at)) : 'Not scheduled'; ?></dd></div></dl><a class="mozzy-overview-resource-link" href="<?php echo esc_url(admin_url('admin.php?page=geckada-backups')); ?>">Manage backups <span aria-hidden="true">→</span></a></section>
                        <section class="mozzy-overview-resource"><span class="mozzy-overview-eyebrow">HELP &amp; FEEDBACK</span><h2>Here to help</h2><button type="button" class="button button-primary" data-open-dialog="mozzy-support-dialog" aria-haspopup="dialog">Contact Geckada</button><a class="mozzy-overview-resource-link" href="https://wordpress.org/support/plugin/mozzy-assistance/" target="_blank" rel="noopener noreferrer">Support forum <span aria-hidden="true">↗</span></a><a class="mozzy-overview-resource-link" href="https://wordpress.org/plugins/mozzy-assistance/" target="_blank" rel="noopener noreferrer">Rate Geckada on WordPress.org <span aria-hidden="true">↗</span></a></section>
                    </aside></div>
                    <?php mozzy_assistance_support_modal(); ?>

                <?php } ?>

                <?php if ($screen === 'backups') { ?>
                    <?php mozzy_assistance_backup_render(); ?>
                <?php } ?>
            </div>
        </div>
    </div>
    <?php
}
