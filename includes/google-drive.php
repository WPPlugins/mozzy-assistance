<?php
/** Managed Google authorization. Backup contents still go directly to Google. */
defined('ABSPATH') || exit;

function mozzy_assistance_google_managed_request($action, $payload = [])
{
    $connector = mozzy_assistance_settings();
    if (empty($connector['token'])) {
        return new WP_Error('mozzy_google', 'Connect this website to Mozzy before connecting Google Drive.');
    }
    $url = rtrim(dirname(dirname(dirname(MOZZY_ASSISTANCE_ENDPOINT))), '/').'/v1/wordpress/google-drive/'.$action;
    $response = wp_remote_post($url, [
        'timeout' => 30, 'redirection' => 0,
        'headers' => ['Authorization' => 'Bearer '.$connector['token'], 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
        'body' => wp_json_encode($payload),
    ]);
    if (is_wp_error($response)) {
        return new WP_Error('mozzy_google', 'Mozzy could not be reached. Try connecting Google Drive again shortly.');
    }
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $status = (int) wp_remote_retrieve_response_code($response);
    if ($status < 200 || $status >= 300 || ! is_array($body)) {
        return new WP_Error('mozzy_google', $status === 503 || $status === 404
            ? 'Easy Google Drive connection is not available yet. Contact the Mozzy operator, or use Advanced setup.'
            : 'Google Drive connection needs attention (HTTP '.$status.'). Reconnect Drive, or contact the Mozzy operator.');
    }
    return $body;
}

function mozzy_assistance_google_connected()
{
    $settings = mozzy_assistance_backup_settings();
    return mozzy_assistance_backup_decrypt($settings['google_managed_grant']) !== ''
        || mozzy_assistance_backup_decrypt($settings['google_refresh_token']) !== '';
}

function mozzy_assistance_google_managed_access_token()
{
    $settings = mozzy_assistance_backup_settings();
    $grant = mozzy_assistance_backup_decrypt($settings['google_managed_grant']);
    $response = mozzy_assistance_google_managed_request('token', ['grant' => $grant]);
    if (is_wp_error($response)) {
        return $response;
    }
    if (empty($response['access_token']) || ! is_string($response['access_token'])) {
        return new WP_Error('mozzy_google', 'Mozzy did not return Google Drive access. Reconnect Google Drive.');
    }
    $encrypted = mozzy_assistance_backup_encrypt($response['access_token']);
    if (is_wp_error($encrypted)) {
        return $encrypted;
    }
    mozzy_assistance_backup_update_settings([
        'google_access_token' => $encrypted,
        'google_token_expires' => time() + max(0, min(3600, (int) ($response['expires_in'] ?? 3600))),
    ]);
    return $response['access_token'];
}

add_action('admin_post_mozzy_assistance_google_managed_connect', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to connect Google Drive.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_google_managed_connect');
    try {
        $state = mozzy_assistance_base64url(random_bytes(32));
        $verifier = mozzy_assistance_base64url(random_bytes(32));
    } catch (Exception $exception) {
        mozzy_assistance_set_notice('error', 'Secure authorization could not start. Try again.');
        mozzy_assistance_backup_redirect();
    }
    $result = mozzy_assistance_google_managed_request('start', [
        'redirect_uri' => admin_url('admin-post.php?action=mozzy_assistance_google_managed_callback'),
        'state' => $state,
        'code_challenge' => mozzy_assistance_base64url(hash('sha256', $verifier, true)),
    ]);
    if (is_wp_error($result)) {
        mozzy_assistance_set_notice('error', $result->get_error_message());
        mozzy_assistance_backup_redirect();
    }
    $url = isset($result['authorization_url']) ? $result['authorization_url'] : '';
    if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https' || wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url(MOZZY_ASSISTANCE_ENDPOINT, PHP_URL_HOST)) {
        mozzy_assistance_set_notice('error', 'Mozzy returned an invalid connection address.');
        mozzy_assistance_backup_redirect();
    }
    set_transient('mozzy_google_managed_'.$state, ['user_id' => get_current_user_id(), 'verifier' => $verifier], 15 * MINUTE_IN_SECONDS);
    wp_safe_redirect($url);
    exit;
});

// The callback is bound to the administrator and an expiring verifier created by a nonce-protected action.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
add_action('admin_post_mozzy_assistance_google_managed_callback', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to connect Google Drive.', 'mozzy-assistance'));
    }
    $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
    $pending = $state !== '' ? get_transient('mozzy_google_managed_'.$state) : false;
    if (! is_array($pending) || (int) $pending['user_id'] !== get_current_user_id()) {
        mozzy_assistance_set_notice('error', 'Google Drive authorization expired. Start again from this website.');
        mozzy_assistance_backup_redirect();
    }
    delete_transient('mozzy_google_managed_'.$state);
    $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
    if ($code === '') {
        mozzy_assistance_set_notice('error', 'Google Drive connection was cancelled. Your existing destination was not changed.');
        mozzy_assistance_backup_redirect();
    }
    $result = mozzy_assistance_google_managed_request('exchange', ['code' => $code, 'code_verifier' => $pending['verifier']]);
    if (is_wp_error($result) || empty($result['grant']) || empty($result['folder_id']) || empty($result['folder_name'])) {
        mozzy_assistance_set_notice('error', is_wp_error($result) ? $result->get_error_message() : 'Google Drive did not return a destination. Reconnect Drive.');
        mozzy_assistance_backup_redirect();
    }
    $grant = mozzy_assistance_backup_encrypt($result['grant']);
    if (is_wp_error($grant)) {
        mozzy_assistance_set_notice('error', 'This server could not securely store the connection.');
        mozzy_assistance_backup_redirect();
    }
    mozzy_assistance_backup_update_settings([
        'google_managed_grant' => $grant,
        'google_refresh_token' => '', 'google_access_token' => '', 'google_token_expires' => 0,
        'google_folder_id' => sanitize_text_field($result['folder_id']),
        'google_folder_name' => sanitize_text_field($result['folder_name']),
    ]);
    mozzy_assistance_set_notice('success', 'Google Drive connected. Backups will upload to '.$result['folder_name'].'.');
    mozzy_assistance_backup_redirect();
});
// phpcs:enable WordPress.Security.NonceVerification.Recommended
