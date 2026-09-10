<?php
/**
 * Plugin Name: Mozzy Assistance
 * Plugin URI: https://mozzy.au/wordpress
 * Description: Monitor, back up and safely maintain WordPress with health checks, protected updates and rollback through Mozzy.
 * Version: 3.1.6
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Mozzy
 * Author URI: https://mozzy.au
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mozzy-assistance
 */
defined('ABSPATH') || exit;

define('MOZZY_ASSISTANCE_VERSION', '3.1.6');
define('MOZZY_ASSISTANCE_ENDPOINT', 'https://mozzy.au/api/v1/assistance/events');
define('MOZZY_ASSISTANCE_CONNECT_URL', 'https://mozzy.au/connect/wordpress');
define('MOZZY_ASSISTANCE_EXCHANGE_URL', 'https://mozzy.au/api/v1/wordpress/pairings/exchange');
define('MOZZY_ASSISTANCE_FILE', __FILE__);
define('MOZZY_ASSISTANCE_DIR', plugin_dir_path(__FILE__));
define('MOZZY_ASSISTANCE_URL', plugin_dir_url(__FILE__));

require_once MOZZY_ASSISTANCE_DIR.'includes/backup.php';
require_once MOZZY_ASSISTANCE_DIR.'includes/inventory-wakeup.php';

function mozzy_assistance_enqueue_admin_assets($hook_suffix)
{
    if (current_user_can('manage_options') && mozzy_assistance_is_enabled()) {
        wp_enqueue_script('heartbeat');
    }

    if (! in_array($hook_suffix, ['toplevel_page_mozzy-assistance', 'mozzy-assistance_page_mozzy-assistance-backups'], true)) {
        return;
    }

    wp_enqueue_style('mozzy-assistance-admin', MOZZY_ASSISTANCE_URL.'assets/admin.css', [], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_script('mozzy-assistance-admin', MOZZY_ASSISTANCE_URL.'assets/admin.js', [], MOZZY_ASSISTANCE_VERSION, true);
}
add_action('admin_enqueue_scripts', 'mozzy_assistance_enqueue_admin_assets');

// Check for commands while an administrator is actively working in WordPress.
// The shared transient limits multiple open tabs to one request every 30 seconds.
add_filter('heartbeat_settings', function ($settings) {
    if (current_user_can('manage_options') && mozzy_assistance_is_enabled()) {
        $settings['interval'] = 30;
    }

    return $settings;
});
add_filter('heartbeat_received', function ($response) {
    if (! current_user_can('manage_options') || ! mozzy_assistance_is_enabled()
        || get_transient('mozzy_assistance_admin_command_check')) {
        return $response;
    }

    set_transient('mozzy_assistance_admin_command_check', 1, 30);
    mozzy_assistance_heartbeat();

    return $response;
});


function mozzy_assistance_settings()
{
    return wp_parse_args((array) get_option('mozzy_assistance_settings', []), [
        'token' => '',
        'connection_id' => '',
        'connection_name' => '',
        'project_name' => '',
        'enabled' => 'no',
    ]);
}

function mozzy_assistance_update_settings($values)
{
    $previous = mozzy_assistance_settings();
    if (isset($values['token']) && $values['token'] !== $previous['token']) {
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
    wp_clear_scheduled_hook('mozzy_assistance_heartbeat');
    wp_clear_scheduled_hook('mozzy_assistance_inventory');
    wp_clear_scheduled_hook('mozzy_assistance_inventory_refresh');
    wp_clear_scheduled_hook('mozzy_assistance_protected_update_process');
    wp_clear_scheduled_hook('mozzy_assistance_recovery_process');
}

function mozzy_assistance_send($payload, $timeout = 4)
{
    if (! mozzy_assistance_is_enabled() || ! function_exists('wp_remote_post')) {
        return new WP_Error('mozzy_disabled', 'Mozzy Assistance is not connected or is paused.');
    }

    $settings = mozzy_assistance_settings();
    $payload['protocol_version'] = 1;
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
            'User-Agent' => 'Mozzy-Assistance/'.MOZZY_ASSISTANCE_VERSION,
            'X-Mozzy-Protocol-Version' => '1',
        ],
        'body' => wp_json_encode($payload),
        'timeout' => $timeout,
        'blocking' => true,
        'data_format' => 'body',
    ]);

    if (mozzy_assistance_response_ok($response)) {
        update_option('mozzy_assistance_last_successful_upload', time(), false);
    }

    return $response;
}

function mozzy_assistance_response_ok($response)
{
    if (is_wp_error($response)) {
        return false;
    }

    $status = wp_remote_retrieve_response_code($response);

    $body = json_decode(wp_remote_retrieve_body($response), true);

    return $status >= 200 && $status < 300
        && (! is_array($body) || ! array_key_exists('accepted', $body) || $body['accepted'] === true);
}

function mozzy_assistance_response_error($response)
{
    if (is_wp_error($response)) {
        $message = $response->get_error_message();
        // Classify transport errors without displaying URLs, credentials or response bodies.
        if (stripos($message, 'cURL error 28') !== false || stripos($message, 'timed out') !== false) {
            return 'The request timed out before Mozzy confirmed receipt. Try again; if it repeats, check the host connection to Mozzy.';
        }
        if (stripos($message, 'cURL error 6:') !== false || stripos($message, 'resolve host') !== false) {
            return 'DNS lookup failed. The host could not resolve the Mozzy server address.';
        }
        if (preg_match('/cURL error (35|51|58|60|77):/i', $message) || stripos($message, 'certificate') !== false) {
            return 'The HTTPS connection failed during TLS or certificate verification. Check the host certificate configuration.';
        }
        if (stripos($message, 'cURL error 7:') !== false) {
            return 'The host could not connect to Mozzy. Check outbound HTTPS access and firewall rules.';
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
            ? 'Mozzy has paused this connection. Resume monitoring in Mozzy and try again.'
            : 'Mozzy responded but did not accept the upload.';
    }

    $guidance = [
        401 => 'Mozzy rejected the connector token. Reconnect this website.',
        403 => 'Access was denied. Check Mozzy account access and firewall rules.',
        404 => 'The connector endpoint was not found. Check the configured Mozzy address.',
        413 => 'The upload was too large for the server to accept.',
        422 => 'Mozzy rejected the submitted data. Check the connector version and server validation logs.',
        429 => 'Too many requests. Wait a minute before trying again.',
    ];

    return 'HTTP '.$status.'. '.(isset($guidance[$status]) ? $guidance[$status]
        : ($status >= 500 ? 'The server returned an error. Check Mozzy and proxy logs, then try again.'
            : 'Mozzy did not confirm the upload. Check the server response in the host logs.'));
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

function mozzy_assistance_heartbeat($timeout = 4)
{
    $started = microtime(true);

    $response = mozzy_assistance_send([
        'event' => 'heartbeat',
        'response_ms' => max(1, (int) round((microtime(true) - $started) * 1000)),
    ], $timeout);
    mozzy_assistance_backup_apply_control_response($response);
    mozzy_assistance_protected_update_apply_control_response($response);
    mozzy_assistance_inventory_apply_control_response($response);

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
        'display' => 'Every five minutes for Mozzy Assistance',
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
    return add_query_arg($parameters, admin_url('admin.php?page=mozzy-assistance'));
}

function mozzy_assistance_backup_admin_url($parameters = [])
{
    return add_query_arg($parameters, admin_url('admin.php?page=mozzy-assistance-backups'));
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
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to connect this website.', 'mozzy-assistance'));
    }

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

    if (! current_user_can('manage_options') || $page !== 'mozzy-assistance') {
        return;
    }

    if (isset($_GET['error'], $_GET['state'])) {
        $state = sanitize_text_field(wp_unslash($_GET['state']));
        delete_transient('mozzy_assistance_pairing_'.$state);
        mozzy_assistance_set_notice('error', 'Mozzy connection was cancelled. No credentials were saved.');
        mozzy_assistance_redirect_to_settings();
    }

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

    if (is_wp_error($response) || ! mozzy_assistance_response_ok($response)) {
        mozzy_assistance_set_notice('error', 'WordPress could not finish the secure exchange with Mozzy. Start the connection again.');
        mozzy_assistance_redirect_to_settings();
    }

    $payload = json_decode(wp_remote_retrieve_body($response), true);

    if (! is_array($payload) || empty($payload['token']) || empty($payload['connection_id'])) {
        mozzy_assistance_set_notice('error', 'Mozzy returned an incomplete connection. Start the connection again.');
        mozzy_assistance_redirect_to_settings();
    }

    mozzy_assistance_update_settings([
        'token' => sanitize_text_field($payload['token']),
        'connection_id' => absint($payload['connection_id']),
        'connection_name' => sanitize_text_field(isset($payload['connection_name']) ? $payload['connection_name'] : ''),
        'project_name' => sanitize_text_field(isset($payload['project_name']) ? $payload['project_name'] : ''),
        'enabled' => 'yes',
    ]);
    mozzy_assistance_schedule_events();
    $response = mozzy_assistance_heartbeat(15);
    mozzy_assistance_set_notice(
        mozzy_assistance_response_ok($response) ? 'success' : 'error',
        mozzy_assistance_response_ok($response)
            ? 'WordPress is securely connected to Mozzy.'
            : 'Connection saved, but the connection test failed. '.mozzy_assistance_response_error($response),
    );
    mozzy_assistance_redirect_to_settings();
});
// phpcs:enable WordPress.Security.NonceVerification.Recommended

add_action('admin_post_mozzy_assistance_manual_connect', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to connect this website.', 'mozzy-assistance'));
    }

    check_admin_referer('mozzy_assistance_manual_connect');
    $token = isset($_POST['connector_token']) ? sanitize_text_field(wp_unslash($_POST['connector_token'])) : '';

    if (strpos($token, 'mz_live_') !== 0 || strlen($token) > 100) {
        mozzy_assistance_set_notice('error', 'Enter a valid Mozzy connector token.');
        mozzy_assistance_redirect_to_settings();
    }

    mozzy_assistance_update_settings([
        'token' => $token,
        'connection_id' => '',
        'connection_name' => 'Manual connection',
        'project_name' => '',
        'enabled' => 'yes',
    ]);
    mozzy_assistance_schedule_events();
    $response = mozzy_assistance_heartbeat(15);
    mozzy_assistance_set_notice(
        mozzy_assistance_response_ok($response) ? 'success' : 'error',
        mozzy_assistance_response_ok($response)
            ? 'Connection test passed. WordPress is connected to Mozzy.'
            : 'The token was saved, but the connection test failed. '.mozzy_assistance_response_error($response),
    );
    mozzy_assistance_redirect_to_settings();
});

add_action('admin_post_mozzy_assistance_action', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage this connection.', 'mozzy-assistance'));
    }

    check_admin_referer('mozzy_assistance_action');
    $action = isset($_POST['mozzy_action']) ? sanitize_key(wp_unslash($_POST['mozzy_action'])) : '';

    if ($action === 'disconnect') {
        mozzy_assistance_clear_events();
        delete_option('mozzy_assistance_settings');
        delete_option('mozzy_assistance_last_successful_upload');
        delete_option('mozzy_assistance_last_inventory_sync');
        mozzy_assistance_set_notice('success', 'Mozzy credentials were removed from this WordPress website.');
    } elseif ($action === 'toggle') {
        $enabled = mozzy_assistance_is_enabled();
        mozzy_assistance_update_settings(['enabled' => $enabled ? 'no' : 'yes']);
        $enabled ? mozzy_assistance_clear_events() : mozzy_assistance_schedule_events();
        mozzy_assistance_set_notice('success', $enabled ? 'Mozzy monitoring is paused.' : 'Mozzy monitoring resumed.');
    } elseif ($action === 'inventory') {
        $response = mozzy_assistance_inventory();
        mozzy_assistance_set_notice(
            mozzy_assistance_response_ok($response) ? 'success' : 'error',
            mozzy_assistance_response_ok($response)
                ? 'Software inventory synced with Mozzy.'
                : 'Software inventory sync failed. '.mozzy_assistance_response_error($response),
        );
    } else {
        $response = mozzy_assistance_heartbeat(15);
        mozzy_assistance_set_notice(
            mozzy_assistance_response_ok($response) ? 'success' : 'error',
            mozzy_assistance_response_ok($response)
                ? 'Connection test passed. Mozzy received the heartbeat.'
                : 'Connection test failed. '.mozzy_assistance_response_error($response),
        );
    }

    mozzy_assistance_redirect_to_settings();
});

add_action('rest_api_init', function () {
    register_rest_route('mozzy/v1', '/health', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => function () {
            global $wpdb;

            // A live database probe is the purpose of this public health endpoint.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $database_ok = $wpdb->get_var('SELECT 1') === '1';
            $healthy = mozzy_assistance_is_enabled() && $database_ok;

            return new WP_REST_Response([
                'healthy' => $healthy,
                'service' => 'wordpress',
                'connector' => MOZZY_ASSISTANCE_VERSION,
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
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128"><path d="M25 25 58 55M103 25 70 55" fill="none" stroke="#ffb89d" stroke-width="18" stroke-linecap="round"/><path d="M24 98V58l40 31 40-31v40" fill="none" stroke="#ff6b35" stroke-width="19" stroke-linecap="round"/><circle cx="64" cy="109" r="8" fill="#ff6b35"/></svg>';

    return 'data:image/svg+xml;base64,'.base64_encode($svg);
}

add_action('admin_menu', function () {
    add_menu_page(
        'Mozzy Assistance',
        'Mozzy Assistance',
        'manage_options',
        'mozzy-assistance',
        'mozzy_assistance_render_admin_page',
        mozzy_assistance_admin_menu_icon(),
        58
    );
    add_submenu_page(
        'mozzy-assistance',
        'Mozzy Assistance Overview',
        'Overview',
        'manage_options',
        'mozzy-assistance',
        'mozzy_assistance_render_admin_page'
    );
    add_submenu_page(
        'mozzy-assistance',
        'Mozzy Assistance Backups',
        'Backups',
        'manage_options',
        'mozzy-assistance-backups',
        'mozzy_assistance_render_backup_page'
    );
});

add_filter('plugin_action_links_'.plugin_basename(__FILE__), function ($links) {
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
    if (! current_user_can('manage_options')) {
        return;
    }

    $settings = mozzy_assistance_settings();
    $configured = mozzy_assistance_is_configured();
    $enabled = mozzy_assistance_is_enabled();
    $last_successful_upload = (int) get_option('mozzy_assistance_last_successful_upload', 0);
    $last_inventory_sync = (int) get_option('mozzy_assistance_last_inventory_sync', 0);
    $notice = get_transient('mozzy_assistance_notice_'.get_current_user_id());
    delete_transient('mozzy_assistance_notice_'.get_current_user_id());
    ?>
    <div class="wrap mozzy-assistance-admin">

        <h1 class="screen-reader-text">Mozzy Assistance</h1>
        <hr class="wp-header-end">

        <div class="mozzy-assistance-shell">
            <header class="mozzy-assistance-hero">
                <div class="mozzy-assistance-brand">
                    <span class="mozzy-assistance-mark" aria-hidden="true"><svg viewBox="0 0 128 128" fill="none"><path d="M25 25 58 55M103 25 70 55" stroke="#ffb89d" stroke-width="18" stroke-linecap="round"/><path d="M24 98V58l40 31 40-31v40" stroke="#ff6b35" stroke-width="19" stroke-linecap="round"/><circle cx="64" cy="109" r="8" fill="#ff6b35"/></svg></span>
                    <div><span><?php echo $screen === 'backups' ? 'Mozzy Assistance' : 'Mozzy'; ?></span><div class="mozzy-assistance-title"><?php echo $screen === 'backups' ? 'Backups' : 'Assistance'; ?></div></div>
                </div>
                <div class="mozzy-assistance-status <?php echo $enabled ? 'is-enabled' : 'is-disabled'; ?>"><?php echo $enabled ? '● Monitoring enabled' : ($configured ? '● Paused' : '○ Not connected'); ?></div>
                <p class="mozzy-assistance-intro"><?php echo $screen === 'backups'
                    ? 'Create, protect, store, recover, and verify website backups independently from Mozzy monitoring.'
                    : 'A private connection for WordPress health, software inventory and supported application errors. Monitoring begins only after you approve the connection.'; ?></p>
            </header>

            <div class="mozzy-assistance-body">
                <?php if (is_array($notice)) { ?>
                    <div class="mozzy-assistance-notice <?php echo $notice['type'] === 'success' ? 'is-success' : 'is-error'; ?>" role="<?php echo $notice['type'] === 'success' ? 'status' : 'alert'; ?>" data-mozzy-notice><?php echo esc_html($notice['message']); ?></div>
                <?php } ?>

                <?php if ($screen === 'overview' && ! $configured) { ?>
                    <section class="mozzy-assistance-connect">
                        <div><h2>Connect to Mozzy</h2><p>Sign in to Mozzy, choose or create a project, and approve this website. The private token is exchanged securely in the background.</p></div>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="mozzy_assistance_connect">
                            <?php wp_nonce_field('mozzy_assistance_connect'); ?>
                            <button class="button button-primary" type="submit">Connect to Mozzy</button>
                        </form>
                    </section>
                    <details class="mozzy-assistance-manual">
                        <summary>Connect with a token instead</summary>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="mozzy_assistance_manual_connect">
                            <?php wp_nonce_field('mozzy_assistance_manual_connect'); ?>
                            <input type="password" name="connector_token" placeholder="mz_live_…" autocomplete="off" required>
                            <button class="button button-secondary" type="submit">Save and test</button>
                        </form>
                    </details>
                <?php } elseif ($screen === 'overview') { ?>
                    <section class="mozzy-assistance-overview" aria-label="Connection details">
                        <div class="mozzy-assistance-stat"><span>Monitoring</span><strong><?php echo $enabled ? 'Enabled' : 'Paused'; ?></strong></div>
                        <div class="mozzy-assistance-stat"><span>Connection</span><strong title="<?php echo esc_attr($settings['connection_name']); ?>"><?php echo esc_html($settings['connection_name'] ?: 'Mozzy connection'); ?></strong></div>
                        <div class="mozzy-assistance-stat"><span>Last inventory sync</span><strong><?php echo $last_inventory_sync ? esc_html(wp_date('j M Y, g:i a', $last_inventory_sync)) : 'Waiting for first sync'; ?></strong></div>
                        <div class="mozzy-assistance-stat"><span>Last successful upload</span><strong><?php echo $last_successful_upload ? esc_html(wp_date('j M Y, g:i a', $last_successful_upload)) : 'No confirmed upload recorded'; ?></strong></div>
                    </section>
                    <p>Mozzy checks website availability separately. A healthy website can still have a failed heartbeat or inventory upload.</p>
                    <section class="mozzy-assistance-privacy"><strong>Private by design</strong>Sends heartbeats, WordPress, PHP, theme and plugin versions, active plugin status, backup progress and destination labels, fatal error messages and file locations, the affected URL, database failures, failed email events, and supported scheduled-task failures. It does not send passwords, cookies, form contents, database records, users, visitor IP addresses, backup archives, storage credentials or recovery keys.</section>
                    <div class="mozzy-assistance-actions">
                        <?php foreach (['test' => 'Test connection', 'inventory' => 'Sync software inventory', 'toggle' => ($enabled ? 'Pause connection' : 'Resume connection'), 'disconnect' => 'Disconnect'] as $action => $label) { ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="mozzy_assistance_action">
                                <input type="hidden" name="mozzy_action" value="<?php echo esc_attr($action); ?>">
                                <?php wp_nonce_field('mozzy_assistance_action'); ?>
                                <button class="button <?php echo $action === 'test' ? 'button-primary' : 'button-secondary'; ?>" type="submit" <?php disabled(! $enabled && in_array($action, ['test', 'inventory'], true)); ?>><?php echo esc_html($label); ?></button>
                            </form>
                        <?php } ?>
                        <span class="mozzy-assistance-version">Connector v<?php echo esc_html(MOZZY_ASSISTANCE_VERSION); ?></span>
                    </div>
                <?php } ?>

                <?php if ($screen === 'backups') { ?>
                    <?php mozzy_assistance_backup_render(); ?>
                <?php } ?>
            </div>
        </div>
    </div>
    <?php
}
