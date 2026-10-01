<?php
/**
 * Optional admin-only branding. This never enqueues on the public site or login page.
 */
defined('ABSPATH') || exit;

function mozzy_assistance_branding_bypass()
{
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This read-only flag changes styling for the current request only.
    return is_admin() && current_user_can('manage_options') && isset($_GET['mozzy_admin_theme'])
        && is_string($_GET['mozzy_admin_theme']) && sanitize_text_field(wp_unslash($_GET['mozzy_admin_theme'])) === 'off';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
}

function mozzy_assistance_hide_legacy_admin_design()
{
    $settings = mozzy_assistance_branding_settings();
    return get_stylesheet() === '121creative-SouthernGulfNRM'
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

function mozzy_assistance_branding_settings()
{
    $saved = (array) get_option('mozzy_assistance_branding', []);
    $settings = wp_parse_args($saved, [
        'enabled' => 'no',
        'appearance_when_off' => 'wordpress',
        'logo_light_id' => isset($saved['logo_id']) ? $saved['logo_id'] : 0,
        'logo_dark_id' => 0,
        'primary' => '#064b67',
        'secondary' => '#086484',
        'mode' => 'light',
    ]);

    $settings['enabled'] = $settings['enabled'] === 'yes' ? 'yes' : 'no';
    $settings['appearance_when_off'] = $settings['appearance_when_off'] === 'theme' ? 'theme' : 'wordpress';
    $settings['logo_light_id'] = absint($settings['logo_light_id']);
    $settings['logo_dark_id'] = absint($settings['logo_dark_id']);
    $settings['mode'] = $settings['mode'] === 'dark' ? 'dark' : 'light';
    foreach (['primary' => '#064b67', 'secondary' => '#086484'] as $key => $default) {
        $color = is_string($settings[$key]) ? sanitize_hex_color($settings[$key]) : false;
        if ($color && strlen($color) === 4) {
            $color = '#'.$color[1].$color[1].$color[2].$color[2].$color[3].$color[3];
        }
        $settings[$key] = $color ?: $default;
    }

    return $settings;
}

function mozzy_assistance_branding_enabled()
{
    $settings = mozzy_assistance_branding_settings();

    return $settings['enabled'] === 'yes' && ! mozzy_assistance_branding_bypass();
}

add_filter('admin_body_class', function ($classes) {
    return mozzy_assistance_branding_enabled() ? $classes.' mozzy-admin-theme ' : $classes;
});

add_action('admin_menu', function () {
    add_submenu_page(
        'mozzy-assistance',
        __('Admin Branding', 'mozzy-assistance'),
        __('Branding', 'mozzy-assistance'),
        'manage_options',
        'mozzy-assistance-branding',
        'mozzy_assistance_render_branding_page'
    );
}, 20);

function mozzy_assistance_branding_logo_url($logo_id)
{
    $logo_id = absint($logo_id);
    if (! $logo_id || ! wp_attachment_is_image($logo_id)) {
        return '';
    }

    return (string) wp_get_attachment_image_url($logo_id, 'medium');
}

function mozzy_assistance_render_branding_page()
{
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage branding.', 'mozzy-assistance'));
    }

    $settings = mozzy_assistance_branding_settings();
    ?>
    <div class="wrap mozzy-branding-settings">
        <h1><?php esc_html_e('Admin Branding', 'mozzy-assistance'); ?></h1>
        <p><?php esc_html_e('Style the WordPress dashboard without changing your public website.', 'mozzy-assistance'); ?></p>
        <?php if (get_stylesheet() === '121creative-SouthernGulfNRM') : ?>
            <div class="notice notice-info inline"><p><?php esc_html_e('121creative Southern Gulf admin design detected. Mozzy suppresses its known design CSS and scripts when Mozzy branding is on or WordPress appearance is selected. Other theme features continue to run.', 'mozzy-assistance'); ?></p></div>
        <?php endif; ?>
        <?php if (mozzy_assistance_branding_bypass()) : ?>
            <div class="notice notice-info"><p><?php esc_html_e('Mozzy styling is off for this page only. Save the settings below to make a lasting change.', 'mozzy-assistance'); ?></p></div>
        <?php endif; ?>
        <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This read-only flag displays a save confirmation. ?>
        <?php if (isset($_GET['updated']) && is_string($_GET['updated']) && sanitize_text_field(wp_unslash($_GET['updated'])) === '1') : ?>
            <div class="notice notice-success is-dismissible mozzy-branding-toast" data-mozzy-branding-toast role="status"><p><?php esc_html_e('Branding settings saved.', 'mozzy-assistance'); ?></p></div>
        <?php endif; ?>
        <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="mozzy_assistance_save_branding">
            <?php wp_nonce_field('mozzy_assistance_save_branding'); ?>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php esc_html_e('Admin theme', 'mozzy-assistance'); ?></th><td>
                    <label class="mozzy-setting-switch"><input type="checkbox" name="enabled" value="yes" role="switch" data-mozzy-admin-theme-switch <?php checked($settings['enabled'], 'yes'); ?>><span class="mozzy-switch-track" aria-hidden="true"></span><span><?php esc_html_e('Enable Mozzy admin branding', 'mozzy-assistance'); ?></span></label>
                    <p class="description"><?php esc_html_e('Changing this switch saves your Branding settings and refreshes the page. Turn it off to stop Mozzy styling; other active themes or plugins may still change the admin.', 'mozzy-assistance'); ?></p>
                    <p><a href="<?php echo esc_url(add_query_arg('mozzy_admin_theme', 'off', admin_url('admin.php?page=mozzy-assistance-branding'))); ?>"><?php esc_html_e('Open this page without Mozzy styling', 'mozzy-assistance'); ?></a></p>
                </td></tr>
                <?php if ($settings['enabled'] === 'yes') : ?>
                <tr><th scope="row"><?php esc_html_e('When branding is off', 'mozzy-assistance'); ?></th><td>
                    <fieldset>
                        <label><input type="radio" name="appearance_when_off" value="wordpress" <?php checked($settings['appearance_when_off'], 'wordpress'); ?>> <?php esc_html_e('Use WordPress admin appearance', 'mozzy-assistance'); ?></label><br>
                        <label><input type="radio" name="appearance_when_off" value="theme" <?php checked($settings['appearance_when_off'], 'theme'); ?>> <?php esc_html_e('Allow the existing theme admin appearance', 'mozzy-assistance'); ?></label>
                    </fieldset>
                </td></tr>
                <?php foreach (['light' => __('Light mode logo', 'mozzy-assistance'), 'dark' => __('Dark mode logo', 'mozzy-assistance')] as $mode => $label) :
                    $logo_url = mozzy_assistance_branding_logo_url($settings['logo_'.$mode.'_id']);
                    ?>
                    <tr><th scope="row"><label for="mozzy-brand-logo-<?php echo esc_attr($mode); ?>"><?php echo esc_html($label); ?></label></th><td>
                        <div class="mozzy-brand-logo-picker" data-mozzy-logo-picker data-mode="<?php echo esc_attr($mode); ?>">
                            <input type="hidden" id="mozzy-brand-logo-<?php echo esc_attr($mode); ?>" name="logo_<?php echo esc_attr($mode); ?>_id" value="<?php echo esc_attr((string) $settings['logo_'.$mode.'_id']); ?>" data-mozzy-logo-id>
                            <img src="<?php echo esc_url($logo_url); ?>" alt="" <?php if (! $logo_url) { ?>hidden<?php } ?> data-mozzy-logo-preview>
                            <button type="button" class="button" data-mozzy-logo-select data-choose-label="<?php echo esc_attr__('Choose logo', 'mozzy-assistance'); ?>" data-change-label="<?php echo esc_attr__('Change logo', 'mozzy-assistance'); ?>"><?php echo esc_html($logo_url ? __('Change logo', 'mozzy-assistance') : __('Choose logo', 'mozzy-assistance')); ?></button>
                            <?php if ($mode === 'light') : ?><button type="button" class="button" data-mozzy-logo-colors <?php if (! $logo_url) { ?>hidden<?php } ?>><?php esc_html_e('Use logo colours', 'mozzy-assistance'); ?></button><?php endif; ?>
                        </div>
                        <p class="description"><?php esc_html_e('Select an image from the Media Library or upload one from your computer, then save Branding to update the admin bar.', 'mozzy-assistance'); ?></p>
                        <?php if ($mode === 'light') : ?><p class="description" data-mozzy-color-status role="status" aria-live="polite"><?php esc_html_e('Selecting a light mode logo fills in matching colours below. You can adjust them before saving.', 'mozzy-assistance'); ?></p><?php endif; ?>
                    </td></tr>
                <?php endforeach; ?>
                <tr><th scope="row"><label for="mozzy-brand-primary"><?php esc_html_e('Primary colour', 'mozzy-assistance'); ?></label></th><td>
                    <input id="mozzy-brand-primary" name="primary" type="color" value="<?php echo esc_attr($settings['primary']); ?>">
                    <p class="description"><?php esc_html_e('Main buttons, links, and menu icons.', 'mozzy-assistance'); ?></p>
                </td></tr>
                <tr><th scope="row"><label for="mozzy-brand-secondary"><?php esc_html_e('Secondary colour', 'mozzy-assistance'); ?></label></th><td>
                    <input id="mozzy-brand-secondary" name="secondary" type="color" value="<?php echo esc_attr($settings['secondary']); ?>">
                    <p class="description"><?php esc_html_e('Hover and active accents.', 'mozzy-assistance'); ?></p>
                </td></tr>
                <tr><th scope="row"><?php esc_html_e('Appearance', 'mozzy-assistance'); ?></th><td>
                    <label class="mozzy-setting-switch"><input type="checkbox" name="mode" value="dark" role="switch" <?php checked($settings['mode'], 'dark'); ?>><span class="mozzy-switch-track" aria-hidden="true"></span><span><?php esc_html_e('Dark mode', 'mozzy-assistance'); ?></span></label>
                    <p class="description"><?php esc_html_e('Switch off for light mode.', 'mozzy-assistance'); ?></p>
                </td></tr>
                <?php endif; ?>
            </table>
            <?php submit_button(__('Save Branding', 'mozzy-assistance')); ?>
        </form>
    </div>
    <?php
}

add_action('admin_post_mozzy_assistance_save_branding', function () {
    if (! current_user_can('manage_options')) {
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
    $primary = isset($_POST['primary']) && is_string($_POST['primary']) ? sanitize_hex_color(wp_unslash($_POST['primary'])) : false;
    $secondary = isset($_POST['secondary']) && is_string($_POST['secondary']) ? sanitize_hex_color(wp_unslash($_POST['secondary'])) : false;
    $branding_fields_present = $previous['enabled'] === 'yes';
    $mode = $branding_fields_present
        ? (isset($_POST['mode']) && is_string($_POST['mode']) && sanitize_text_field(wp_unslash($_POST['mode'])) === 'dark' ? 'dark' : 'light')
        : $previous['mode'];
    $appearance_when_off = $branding_fields_present
        ? (isset($_POST['appearance_when_off']) && is_string($_POST['appearance_when_off']) && sanitize_text_field(wp_unslash($_POST['appearance_when_off'])) === 'theme' ? 'theme' : 'wordpress')
        : $previous['appearance_when_off'];

    update_option('mozzy_assistance_branding', [
        'enabled' => isset($_POST['enabled']) && is_string($_POST['enabled']) && sanitize_text_field(wp_unslash($_POST['enabled'])) === 'yes' ? 'yes' : 'no',
        'appearance_when_off' => $appearance_when_off,
        'logo_light_id' => $logo_ids['logo_light_id'],
        'logo_dark_id' => $logo_ids['logo_dark_id'],
        'primary' => $primary ?: $previous['primary'],
        'secondary' => $secondary ?: $previous['secondary'],
        'mode' => $mode,
    ], false);

    wp_safe_redirect(add_query_arg('updated', '1', admin_url('admin.php?page=mozzy-assistance-branding')));
    exit;
});

add_action('admin_enqueue_scripts', function ($hook_suffix) {
    if ($hook_suffix === 'mozzy_page_mozzy-assistance-branding') {
        wp_enqueue_media();
        wp_enqueue_script('mozzy-assistance-branding-settings', MOZZY_ASSISTANCE_URL.'assets/branding/settings.js', ['jquery'], MOZZY_ASSISTANCE_VERSION, true);
        wp_enqueue_style('mozzy-assistance-branding-settings', MOZZY_ASSISTANCE_URL.'assets/branding/settings.css', [], MOZZY_ASSISTANCE_VERSION);
    }

    if (! mozzy_assistance_branding_enabled()) {
        return;
    }

    $settings = mozzy_assistance_branding_settings();
    $base = MOZZY_ASSISTANCE_URL.'assets/branding/';
    wp_enqueue_style('mozzy-assistance-branding-icons', $base.'icons.css', [], MOZZY_ASSISTANCE_VERSION);
    wp_enqueue_style('mozzy-assistance-branding', $base.'admin.css', ['mozzy-assistance-branding-icons'], MOZZY_ASSISTANCE_VERSION);
    wp_add_inline_style('mozzy-assistance-branding', 'body.wp-admin.mozzy-admin-theme{--creative-brand:'.esc_attr($settings['primary']).';--creative-brand-hover:'.esc_attr($settings['secondary']).';}');
    if ($settings['mode'] === 'dark') {
        wp_enqueue_style('mozzy-assistance-branding-dark', $base.'dark.css', ['mozzy-assistance-branding'], MOZZY_ASSISTANCE_VERSION);
    }
    wp_enqueue_script('mozzy-assistance-branding-navigation', $base.'navigation.js', [], MOZZY_ASSISTANCE_VERSION, true);
    wp_enqueue_script('mozzy-assistance-branding-actions', $base.'actions.js', [], MOZZY_ASSISTANCE_VERSION, true);
}, 100);

add_action('admin_bar_menu', function ($bar) {
    if (! is_admin() || ! mozzy_assistance_branding_enabled()) {
        return;
    }

    $settings = mozzy_assistance_branding_settings();
    $logo_url = mozzy_assistance_branding_logo_url($settings['logo_'.$settings['mode'].'_id']);
    if (! $logo_url) {
        return;
    }

    $bar->remove_node('wp-logo');
    $bar->add_node([
        'id' => 'mozzy-brand-logo',
        'title' => '<img src="'.esc_url($logo_url).'" alt="'.esc_attr(get_bloginfo('name')).'">',
        'href' => admin_url(),
        'meta' => ['title' => get_bloginfo('name')],
    ]);
}, 1000);
