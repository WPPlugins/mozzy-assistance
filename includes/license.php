<?php
/** Website activations use the existing private Mozzy connection token. */
defined('ABSPATH') || exit;

function mozzy_assistance_license_apply($payload)
{
    $license = isset($payload['license']) && is_array($payload['license']) ? $payload['license'] : [];
    if (empty($license['id']) || ! is_string($license['id']) || ($license['status'] ?? '') !== 'active') return;
    $was_paid = mozzy_assistance_license_module_allowed('branding');
    mozzy_assistance_update_settings(['license' => [
        'id' => sanitize_text_field($license['id']),
        'status' => 'active',
        'plan' => sanitize_text_field(is_string($license['plan'] ?? null) ? $license['plan'] : ''),
        'plan_slug' => sanitize_key(is_string($license['plan_slug'] ?? null) ? $license['plan_slug'] : ''),
        'plans_url' => esc_url_raw(is_string($license['plans_url'] ?? null) ? $license['plans_url'] : ''),
        'project_limit' => isset($license['project_limit']) ? absint($license['project_limit']) : null,
        'projects_used' => absint($license['projects_used'] ?? 0),
        'checked_at' => time(),
    ]]);
    if (! mozzy_assistance_license_module_allowed('branding') && ($was_paid || get_option('mozzy_assistance_branding_sync', null) !== null)) mozzy_assistance_license_clear_cache();
}

/** Paid modules are enabled by the connected Mozzy workspace owner's plan. */
function mozzy_assistance_license_module_allowed($section)
{
    if (! in_array($section, ['branding', 'tuner', 'access'], true)) return true;
    $settings = mozzy_assistance_settings();
    $license = isset($settings['license']) && is_array($settings['license']) ? $settings['license'] : [];
    if (empty($settings['token']) || empty($license['id']) || ($license['status'] ?? '') !== 'active') return false;
    // Older Mozzy servers supplied only the plan name. Prefer the stable slug when present.
    $plan = ! empty($license['plan_slug']) ? $license['plan_slug'] : ($license['plan'] ?? '');
    return is_string($plan) && in_array(strtolower(trim($plan)), ['studio', 'pro', 'agency'], true);
}

/** Discard account-specific state without deleting the site's saved configuration. */
function mozzy_assistance_license_clear_cache()
{
    delete_option('mozzy_assistance_branding_sync');
    delete_transient('mozzy_assistance_admin_command_check');
}

function mozzy_assistance_license_check_failure($response)
{
    if (is_wp_error($response) || ! in_array(wp_remote_retrieve_response_code($response), [401, 403], true)) return;
    $settings = mozzy_assistance_settings();
    if (! empty($settings['license']) && is_array($settings['license'])) {
        $license = $settings['license'];
        $license['status'] = 'attention';
        mozzy_assistance_update_settings(['license' => $license]);
        mozzy_assistance_license_clear_cache();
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

/** Show the Branding offer without exposing a paid settings page to Free accounts. */
function mozzy_assistance_license_branding_promotion()
{
    $included = mozzy_assistance_license_module_allowed('branding');
    $settings = mozzy_assistance_settings();
    $plans_url = isset($settings['license']['plans_url']) && is_string($settings['license']['plans_url']) ? $settings['license']['plans_url'] : '';
    ?>
    <section class="mozzy-overview-resource mozzy-branding-offer" aria-labelledby="mozzy-branding-offer-title">
        <span class="mozzy-overview-eyebrow"><?php esc_html_e('PRO & AGENCY', 'mozzy-assistance'); ?></span>
        <svg class="mozzy-branding-offer-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 2.5 6.5L21 12l-6.5 2.5L12 21l-2.5-6.5L3 12l6.5-2.5L12 3Z"/><path d="M20 2v4m-2-2h4"/></svg>
        <h2 id="mozzy-branding-offer-title"><?php esc_html_e('Make WordPress your own', 'mozzy-assistance'); ?></h2>
        <p><?php esc_html_e('Add your logo, choose your brand colours, and create a branded login experience for your team and clients. Custom branding is included with Pro and Agency.', 'mozzy-assistance'); ?></p>
        <?php if ($included && mozzy_assistance_access_allowed('branding')) { ?>
            <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=mozzy-assistance-branding')); ?>"><?php esc_html_e('Manage branding', 'mozzy-assistance'); ?></a>
        <?php } elseif ($included) { ?>
            <p class="mozzy-branding-offer-note"><?php esc_html_e('Included in your plan. Ask your site administrator to set up Branding.', 'mozzy-assistance'); ?></p>
        <?php } elseif ($plans_url !== '') { ?>
            <a class="button button-primary" href="<?php echo esc_url($plans_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Explore Pro & Agency', 'mozzy-assistance'); ?><span class="screen-reader-text"><?php esc_html_e(' (opens in a new tab)', 'mozzy-assistance'); ?></span></a>
        <?php } else { ?>
            <button type="button" class="button button-primary" data-open-dialog="mozzy-support-dialog" aria-haspopup="dialog"><?php esc_html_e('Ask about Pro & Agency', 'mozzy-assistance'); ?></button>
        <?php } ?>
    </section>
    <?php
}
