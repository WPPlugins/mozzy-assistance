<?php
/** Geckada-specific access. WordPress administrator privileges remain unchanged. */
defined('ABSPATH') || exit;

function mozzy_assistance_access_settings()
{
    return wp_parse_args((array) get_option('mozzy_assistance_access', []), ['owner' => 0, 'administrators' => [], 'version' => 1]);
}

function mozzy_assistance_access_initialize()
{
    if (get_option('mozzy_assistance_access', null) !== null) return;
    // Existing installations start with their earliest administrator; new installs use the activating administrator.
    $admins = get_users(['role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1]);
    $owner = doing_action('activate_'.plugin_basename(MOZZY_ASSISTANCE_FILE)) ? get_current_user_id() : ($admins ? $admins[0]->ID : 0);
    if ($owner && user_can($owner, 'manage_options')) add_option('mozzy_assistance_access', ['owner' => (int) $owner, 'administrators' => []], '', false);
}
add_action('init', 'mozzy_assistance_access_initialize', 0);
register_activation_hook(MOZZY_ASSISTANCE_FILE, 'mozzy_assistance_access_initialize');

function mozzy_assistance_access_modules()
{
    return ['overview' => 'Overview', 'branding' => 'Branding', 'backups' => 'Backups', 'restore' => 'Restore & Migrate', 'tuner' => 'Tuner', 'access' => 'Access'];
}

function mozzy_assistance_access_allowed($section = 'overview', $user_id = null)
{
    $user_id = $user_id === null ? get_current_user_id() : (int) $user_id;
    if (!$user_id || ! mozzy_assistance_license_module_allowed($section)) return false;
    if (is_multisite() && is_super_admin($user_id)) return true;
    if (!user_can($user_id, 'manage_options')) return false;
    $settings = mozzy_assistance_access_settings();
    if ((int) $settings['owner'] === $user_id) return true;
    $modules = array_keys(mozzy_assistance_access_modules());
    $grants = (array) ($settings['administrators'][$user_id] ?? []);
    $grants = array_filter(array_intersect($grants, $modules), 'mozzy_assistance_license_module_allowed');
    if ($section === 'menu') return count($grants) > 0;
    if (!in_array($section, $modules, true)) return false;
    // Existing delegated accounts retain their implicit Overview until the table is saved.
    if ($section === 'overview' && (int) $settings['version'] < 2) return count($grants) > 0;
    return in_array($section, $grants, true);
}

add_filter('map_meta_cap', function ($caps, $cap, $user_id) {
    if (strpos($cap, 'mozzy_access_') !== 0) return $caps;
    return mozzy_assistance_access_allowed(substr($cap, 13), $user_id) ? ['exist'] : ['do_not_allow'];
}, 10, 3);

function mozzy_assistance_access_action_section($action)
{
    $sections = [
        'mozzy_assistance_save_branding' => 'branding',
        'mozzy_assistance_import' => 'restore',
        'mozzy_assistance_restore_start' => 'restore',
        'mozzy_assistance_restore_job_action' => 'restore',
        'mozzy_assistance_google_managed_connect' => 'restore',
        'mozzy_assistance_google_managed_callback' => 'restore',
        'mozzy_assistance_google_connect' => 'restore',
        'mozzy_assistance_google_callback' => 'restore',
        'mozzy_assistance_save_access' => 'access',
        'mozzy_assistance_tuner_checks' => 'tuner',
        'mozzy_assistance_save_tuner' => 'tuner',
        'mozzy_assistance_support' => 'overview',
        'mozzy_assistance_license_sync' => 'overview',
        'mozzy_assistance_prepare_downloads' => 'backups',
        'mozzy_assistance_bundle_download' => 'backups',
        'mozzy_assistance_backup_now' => 'backups',
        'mozzy_assistance_backup_job_action' => 'backups',
        'mozzy_assistance_backup_download' => 'backups',
        'mozzy_assistance_backup_progress' => 'backups',
        'mozzy_assistance_backup_resume_batch' => 'backups',
        'mozzy_assistance_backup_cancel' => 'backups',
        'mozzy_assistance_backup_size' => 'backups',
        'mozzy_assistance_backup_diagnostics' => 'backups',
        'mozzy_diagnostics_visibility' => 'backups',
    ];
    // Unknown actions and backup-destination/monitoring settings remain owner-only.
    return $sections[$action] ?? 'owner';
}

add_action('admin_init', function () {
    $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
    if (strpos($action, 'mozzy_') !== 0) return;
    // Restore progress validates a short-lived, job-scoped capability in its own handler.
    if ($action === 'mozzy_assistance_restore_progress') return;
    if (mozzy_assistance_access_allowed(mozzy_assistance_access_action_section($action))) return;
    if (wp_doing_ajax()) wp_send_json_error(['message' => __('You do not have access to this Geckada action.', 'mozzy-assistance')], 403);
    wp_die(esc_html__('You do not have access to this Geckada action.', 'mozzy-assistance'), '', ['response' => 403]);
}, 1);

add_action('admin_menu', function () {
    add_submenu_page('geckada', __('Geckada Access', 'mozzy-assistance'), __('Access', 'mozzy-assistance'), 'mozzy_access_access', 'geckada-access', 'mozzy_assistance_access_render');
}, 30);

// Keep navigation usable when Overview is deliberately unchecked.
add_action('admin_menu', function () {
    if (!mozzy_assistance_access_allowed('overview')) remove_submenu_page('geckada', 'geckada');
}, 999);
add_action('admin_init', function () {
    global $pagenow;
    if ($pagenow !== 'admin.php' || ($_GET['page'] ?? '') !== 'geckada' || mozzy_assistance_access_allowed('overview') || !mozzy_assistance_access_allowed('menu')) return;
    foreach (array_keys(mozzy_assistance_access_modules()) as $section) {
        if ($section === 'overview' || !mozzy_assistance_access_allowed($section)) continue;
        wp_safe_redirect(admin_url('admin.php?page=geckada-'.$section));
        exit;
    }
}, 2);

function mozzy_assistance_access_render()
{
    if (!mozzy_assistance_access_allowed('access')) wp_die(esc_html__('You need Access permission and an active Pro or Agency plan.', 'mozzy-assistance'), '', ['response' => 403]);
    $settings = mozzy_assistance_access_settings();
    $admins = get_users(['role' => 'administrator', 'orderby' => 'display_name', 'order' => 'ASC']);
    ?>
    <div class="wrap mozzy-access-settings">
      <div class="mozzy-tool-brand-heading"><span class="mozzy-assistance-mark" aria-hidden="true"><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/geckada-icon.webp'); ?>" alt="" width="36" height="36"></span><div><span class="mozzy-backups-brand-label">Geckada</span>
      <h1><?php esc_html_e('Access', 'mozzy-assistance'); ?></h1></div></div>
      <p><?php esc_html_e('Choose which Geckada modules each administrator can use.', 'mozzy-assistance'); ?></p>
      <?php if (isset($_GET['saved'])) { ?><div data-geckada-toast role="status"><p><?php esc_html_e('Geckada access saved.', 'mozzy-assistance'); ?></p></div><?php } ?>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="mozzy_assistance_save_access">
        <?php wp_nonce_field('mozzy_assistance_save_access'); ?>
        <div class="mozzy-access-table-scroll" role="region" aria-label="Administrator module permissions" tabindex="0"><table class="widefat striped"><thead><tr><th scope="col"><?php esc_html_e('Administrator', 'mozzy-assistance'); ?></th><?php foreach (mozzy_assistance_access_modules() as $label) { ?><th scope="col"><?php echo esc_html($label); ?></th><?php } ?></tr></thead><tbody>
          <?php foreach ($admins as $admin) { $owner = (int) $settings['owner'] === (int) $admin->ID; ?><tr>
            <th scope="row"><?php echo esc_html($admin->display_name === $admin->user_login || $admin->display_name === '' ? $admin->user_login : $admin->display_name.' ('.$admin->user_login.')'); ?><?php if ($owner) { ?> <span>— <?php esc_html_e('Full access', 'mozzy-assistance'); ?></span><?php } ?></th>
            <?php foreach (mozzy_assistance_access_modules() as $section => $label) { ?><td><label><input type="checkbox" name="administrators[<?php echo esc_attr($admin->ID); ?>][]" value="<?php echo esc_attr($section); ?>" <?php checked(mozzy_assistance_access_allowed($section, $admin->ID)); ?> <?php disabled($owner); ?>><span class="screen-reader-text"><?php echo esc_html($label.' for '.$admin->user_login); ?></span></label></td><?php } ?>
          </tr><?php } ?>
        </tbody></table></div>
        <?php submit_button(__('Save Access', 'mozzy-assistance')); ?>
      </form>
    </div>
    <?php
}

add_action('admin_post_mozzy_assistance_save_access', function () {
    if (!mozzy_assistance_access_allowed('access')) wp_die('Not allowed.', '', ['response' => 403]);
    check_admin_referer('mozzy_assistance_save_access');
    $owner = (int) mozzy_assistance_access_settings()['owner'];
    $eligible = wp_list_pluck(get_users(['role' => 'administrator']), 'ID');
    if (!$owner || !in_array($owner, array_map('intval', $eligible), true) || !user_can($owner, 'manage_options')) wp_die(esc_html__('The full-access administrator is no longer eligible. Restore their WordPress administrator role before saving access.', 'mozzy-assistance'), '', ['response' => 400]);
    $grants = [];
    $posted = isset($_POST['administrators']) && is_array($_POST['administrators']) ? wp_unslash($_POST['administrators']) : [];
    foreach ($posted as $id => $sections) {
        $id = absint($id);
        if ($id === $owner || !in_array($id, array_map('intval', $eligible), true) || !is_array($sections)) continue;
        $sections = array_values(array_unique(array_intersect(array_filter($sections, 'is_string'), array_keys(mozzy_assistance_access_modules()))));
        if ($sections) $grants[$id] = $sections;
    }
    update_option('mozzy_assistance_access', ['owner' => $owner, 'administrators' => $grants, 'version' => 2], false);
    $target = mozzy_assistance_access_allowed('access') ? admin_url('admin.php?page=geckada-access&saved=1') : admin_url();
    wp_safe_redirect($target);
    exit;
});
