<?php
/** Website activations use the existing private Mozzy connection token. */
defined('ABSPATH') || exit;

function mozzy_assistance_license_apply($payload)
{
    $license = isset($payload['license']) && is_array($payload['license']) ? $payload['license'] : [];
    if (empty($license['id']) || ! is_string($license['id']) || ($license['status'] ?? '') !== 'active') return;
    mozzy_assistance_update_settings(['license' => [
        'id' => sanitize_text_field($license['id']),
        'status' => 'active',
        'plan' => sanitize_text_field(is_string($license['plan'] ?? null) ? $license['plan'] : ''),
        'project_limit' => isset($license['project_limit']) ? absint($license['project_limit']) : null,
        'projects_used' => absint($license['projects_used'] ?? 0),
        'checked_at' => time(),
    ]]);
}

function mozzy_assistance_license_check_failure($response)
{
    if (is_wp_error($response) || ! in_array(wp_remote_retrieve_response_code($response), [401, 403], true)) return;
    $settings = mozzy_assistance_settings();
    if (! empty($settings['license']) && is_array($settings['license'])) {
        $license = $settings['license'];
        $license['status'] = 'attention';
        mozzy_assistance_update_settings(['license' => $license]);
    }
}

function mozzy_assistance_license_markup()
{
    $settings = mozzy_assistance_settings();
    $license = isset($settings['license']) && is_array($settings['license']) ? $settings['license'] : [];
    if (empty($settings['token'])) return;
    if (empty($license['id'])) {
        echo '<p class="mozzy-overview-note">Website activation will be confirmed on the next successful connection check.</p>';
        return;
    }
    $over_limit = isset($license['project_limit']) && $license['projects_used'] > $license['project_limit'];
    $fresh = time() - (int) ($license['checked_at'] ?? 0) < DAY_IN_SECONDS;
    ?>
    <div class="mozzy-sync-pills mozzy-license-status"><span title="<?php echo esc_attr('Activation '.$license['id']); ?>"><strong><?php echo esc_html($license['plan']); ?></strong> · <?php echo ($license['status'] ?? '') === 'attention' ? 'Check connection' : ($fresh ? 'Activation verified' : 'Previously verified'); ?></span><span<?php if ($over_limit) { ?> class="mozzy-license-over-limit" title="Existing connections remain active. Reduce project usage or change your plan to add another website."<?php } ?>><?php echo esc_html((string) $license['projects_used']); ?> projects · <?php if (isset($license['project_limit'])) { ?>Limit: <strong><?php echo esc_html((string) $license['project_limit']); ?> projects</strong><?php } else { ?>Unlimited<?php } ?></span></div>
    <?php
}


function mozzy_assistance_license_sync()
{
    if (! current_user_can('manage_options')) wp_send_json_error(['message' => 'Administrator access is required.'], 403);
    check_ajax_referer('mozzy_assistance_license_sync', 'nonce');
    $settings = mozzy_assistance_settings();
    if (empty($settings['token'])) wp_send_json_error(['message' => 'Connect this website to Mozzy first.'], 403);
    $response = wp_remote_post(preg_replace('~/assistance/events$~', '/wordpress/license', MOZZY_ASSISTANCE_ENDPOINT), [
        'timeout' => 10, 'redirection' => 0,
        'headers' => ['Authorization' => 'Bearer '.$settings['token'], 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
        'body' => wp_json_encode(['site_url' => home_url('/')]),
    ]);
    $payload = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
    if ($code !== 200 || ! is_array($payload) || empty($payload['license']['id']) || ! is_string($payload['license']['id']) || ($payload['license']['status'] ?? '') !== 'active') {
        mozzy_assistance_license_check_failure($response);
        $message = $code === 404 ? 'Your Mozzy server needs the licensing update before this plan can refresh.' : 'Unable to verify the current plan. Showing the last saved details.';
        if ($code === 401 || $code === 403) $message = 'Mozzy could not verify this website activation. Check the account and project connection.';
        ob_start();
        mozzy_assistance_license_markup();
        $html = ob_get_clean();
        wp_send_json_error(['message' => $message, 'html' => $html], 502);
    }
    mozzy_assistance_license_apply($payload);
    ob_start();
    mozzy_assistance_license_markup();
    $html = ob_get_clean();
    wp_send_json_success(['html' => $html, 'message' => 'Plan checked with Mozzy just now.']);
}
add_action('wp_ajax_mozzy_assistance_license_sync', 'mozzy_assistance_license_sync');

function mozzy_assistance_license_render()
{
    if (empty(mozzy_assistance_settings()['token'])) return;
    ?>
    <div class="mozzy-license-panel" data-license-sync data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_assistance_license_sync')); ?>">
        <div data-license-content><?php mozzy_assistance_license_markup(); ?></div>
    </div>
    <?php
}
