<?php
defined('ABSPATH') || exit;

// add_option is atomic across workers; expired locks recover after an interrupted request.
function mozzy_assistance_inventory_lock($name, $seconds)
{
    $key = 'mozzy_assistance_inventory_lock_'.$name;
    $expires = (int) get_option($key, 0);
    if ($expires && $expires < time()) {
        delete_option($key);
    }

    return add_option($key, time() + $seconds, '', false);
}

function mozzy_assistance_inventory_wakeup_permission($request)
{
    $settings = mozzy_assistance_settings();
    $body = $request->get_body();
    $payload = json_decode($body, true);
    if (! mozzy_assistance_is_enabled() || empty($settings['token']) || strlen($body) > 1024
        || ! is_array($payload) || ! is_numeric($payload['timestamp'] ?? null)
        || abs(time() - (int) $payload['timestamp']) > 60
        || ! preg_match('/^[a-f0-9-]{36}$/D', (string) ($payload['nonce'] ?? ''))
        || ! preg_match('/^[a-f0-9-]{36}$/D', (string) ($payload['command_id'] ?? ''))
        || ! hash_equals(hash_hmac('sha256', 'mozzy-inventory-wakeup-v1\n'.$body, $settings['token']), (string) $request->get_header('x-mozzy-signature'))) {
        return new WP_Error('mozzy_wakeup_denied', 'Invalid wake-up request.', ['status' => 403]);
    }

    // Keep only the most recent nonce. The timestamp must also advance, preventing
    // older signed requests being replayed after a newer request has been accepted.
    if (! mozzy_assistance_inventory_lock('wakeup', 10)) {
        return new WP_Error('mozzy_wakeup_busy', 'Try the regular heartbeat.', ['status' => 429]);
    }
    $last = (array) get_option('mozzy_assistance_inventory_wakeup_seen', []);
    if ((int) ($last['timestamp'] ?? 0) >= (int) $payload['timestamp']) {
        return new WP_Error('mozzy_wakeup_replayed', 'Wake-up already received.', ['status' => 409]);
    }
    update_option('mozzy_assistance_inventory_wakeup_seen', [
        'timestamp' => (int) $payload['timestamp'], 'nonce' => $payload['nonce'],
    ], false);

    return true;
}

add_action('rest_api_init', function () {
    register_rest_route('mozzy/v1', '/inventory-wakeup', [
        'methods' => 'POST',
        'permission_callback' => 'mozzy_assistance_inventory_wakeup_permission',
        'callback' => function () {
            // Retrieve all controls through the existing authenticated outbound channel.
            // The incoming request cannot supply update targets or run arbitrary commands.
            $before = (array) get_option('mozzy_assistance_branding_sync', []);
            mozzy_assistance_heartbeat(15);
            $after = (array) get_option('mozzy_assistance_branding_sync', []);
            if ((int) ($after['version'] ?? 0) > (int) ($before['version'] ?? 0)
                || (int) ($after['attempted_version'] ?? 0) > (int) ($before['attempted_version'] ?? 0)) {
                // Report the applied version or an asset error without waiting for cron.
                mozzy_assistance_heartbeat(15);
            }

            return new WP_REST_Response(['received' => true], 200);
        },
    ]);
});
