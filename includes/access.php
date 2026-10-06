<?php
/** Mozzy-specific access. WordPress administrator privileges remain unchanged. */
defined('ABSPATH') || exit;

function mozzy_assistance_access_settings()
{
    return wp_parse_args((array) get_option('mozzy_assistance_access', []), ['owner' => 0, 'administrators' => []]);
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

function mozzy_assistance_access_allowed($section = 'overview', $user_id = null)
{
    $user_id = $user_id === null ? get_current_user_id() : (int) $user_id;
    if (!$user_id || ! mozzy_assistance_license_module_allowed($section)) return false;
    if (is_multisite() && is_super_admin($user_id)) return true;
    if (!user_can($user_id, 'manage_options')) return false;
    $settings = mozzy_assistance_access_settings();
    if ((int) $settings['owner'] === $user_id) return true;
    if (!in_array($section, ['overview', 'branding', 'backups', 'tuner'], true)) return false;
    $grants = (array) ($settings['administrators'][$user_id] ?? []);
    $grants = array_filter(array_intersect($grants, ['branding', 'backups', 'tuner']), 'mozzy_assistance_license_module_allowed');
    return $section === 'overview' ? count($grants) > 0 : in_array($section, $grants, true);
}

add_filter('map_meta_cap', function ($caps, $cap, $user_id) {
    if (strpos($cap, 'mozzy_access_') !== 0) return $caps;
    return mozzy_assistance_access_allowed(substr($cap, 13), $user_id) ? ['exist'] : ['do_not_allow'];
}, 10, 3);

function mozzy_assistance_access_action_section($action)
{
    $sections = [
        'mozzy_assistance_save_branding' => 'branding',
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
    // Unknown Mozzy actions, connection settings and destructive operations are owner-only.
    return $sections[$action] ?? 'owner';
}

add_action('admin_init', function () {
    $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
    if (strpos($action, 'mozzy_') !== 0) return;
    if (mozzy_assistance_access_allowed(mozzy_assistance_access_action_section($action))) return;
    if (wp_doing_ajax()) wp_send_json_error(['message' => __('You do not have access to this Mozzy action.', 'mozzy-assistance')], 403);
    wp_die(esc_html__('You do not have access to this Mozzy action.', 'mozzy-assistance'), '', ['response' => 403]);
}, 1);

add_action('admin_menu', function () {
    add_submenu_page('mozzy-assistance', __('Mozzy Access', 'mozzy-assistance'), __('Access', 'mozzy-assistance'), 'mozzy_access_access', 'mozzy-assistance-access', 'mozzy_assistance_access_render');
}, 30);

function mozzy_assistance_access_render()
{
    if (!mozzy_assistance_access_allowed('access')) wp_die(esc_html__('Access settings require Pro or Agency and the administrator with full access.', 'mozzy-assistance'), '', ['response' => 403]);
    $settings = mozzy_assistance_access_settings();
    $admins = get_users(['role' => 'administrator', 'orderby' => 'display_name', 'order' => 'ASC']);
    ?>
    <div class="wrap mozzy-access-settings">
      <h1><?php esc_html_e('Mozzy Access', 'mozzy-assistance'); ?></h1>
      <p><?php esc_html_e('Choose the WordPress administrator with full access and the sections other administrators can use. Other users have no Mozzy access.', 'mozzy-assistance'); ?></p>
      <?php if (isset($_GET['saved'])) { ?><div class="notice notice-success"><p><?php esc_html_e('Mozzy access saved.', 'mozzy-assistance'); ?></p></div><?php } ?>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="mozzy_assistance_save_access">
        <?php wp_nonce_field('mozzy_assistance_save_access'); ?>
        <h2><?php esc_html_e('Plugin administrator', 'mozzy-assistance'); ?></h2>
        <table class="form-table" role="presentation"><tr><th scope="row"><label for="mozzy-access-owner"><?php esc_html_e('Administrator with full access', 'mozzy-assistance'); ?></label></th><td>
          <select name="owner" id="mozzy-access-owner" required>
            <?php foreach ($admins as $admin) { ?><option value="<?php echo esc_attr($admin->ID); ?>" <?php selected((int) $settings['owner'], $admin->ID); ?>><?php echo esc_html($admin->display_name === $admin->user_login || $admin->display_name === '' ? $admin->user_login : $admin->display_name.' ('.$admin->user_login.')'); ?></option><?php } ?>
          </select>
          <p class="description"><?php esc_html_e('This WordPress administrator manages Mozzy connections, backups, recovery keys, and access permissions for this website, including restoring and deleting backups. Selecting another administrator removes your full access unless you are a Multisite Super Admin.', 'mozzy-assistance'); ?></p>
        </td></tr></table>
        <h2><?php esc_html_e('Allowed administrators', 'mozzy-assistance'); ?></h2>
        <p><?php esc_html_e('Select the sections each administrator can use. Backups access allows creating and downloading backups; backup settings, restoration and deletion are restricted to the administrator with full access.', 'mozzy-assistance'); ?></p>
        <table class="widefat striped"><thead><tr><th scope="col"><?php esc_html_e('Administrator', 'mozzy-assistance'); ?></th><?php foreach (['branding' => 'Branding', 'backups' => 'Backups', 'tuner' => 'Tuner'] as $label) { ?><th scope="col"><?php echo esc_html($label); ?></th><?php } ?></tr></thead><tbody>
          <?php foreach ($admins as $admin) { $owner = (int) $settings['owner'] === (int) $admin->ID; ?><tr>
            <th scope="row"><?php echo esc_html($admin->display_name === $admin->user_login || $admin->display_name === '' ? $admin->user_login : $admin->display_name.' ('.$admin->user_login.')'); ?><?php if ($owner) { ?> <span>— <?php esc_html_e('Full access', 'mozzy-assistance'); ?></span><?php } ?></th>
            <?php foreach (['branding' => 'Branding', 'backups' => 'Backups', 'tuner' => 'Tuner'] as $section => $label) { ?><td><label><input type="checkbox" name="administrators[<?php echo esc_attr($admin->ID); ?>][]" value="<?php echo esc_attr($section); ?>" <?php checked($owner || in_array($section, (array) ($settings['administrators'][$admin->ID] ?? []), true)); ?> <?php disabled($owner); ?>><span class="screen-reader-text"><?php echo esc_html($label.' for '.$admin->user_login); ?></span></label></td><?php } ?>
          </tr><?php } ?>
        </tbody></table>
        <?php submit_button(__('Save Access', 'mozzy-assistance')); ?>
      </form>
    </div>
    <?php
}

add_action('admin_post_mozzy_assistance_save_access', function () {
    if (!mozzy_assistance_access_allowed('access')) wp_die('Not allowed.', '', ['response' => 403]);
    check_admin_referer('mozzy_assistance_save_access');
    $owner = isset($_POST['owner']) ? absint($_POST['owner']) : 0;
    $eligible = wp_list_pluck(get_users(['role' => 'administrator']), 'ID');
    if (!$owner || !in_array($owner, array_map('intval', $eligible), true) || !user_can($owner, 'manage_options')) wp_die(esc_html__('Choose an existing WordPress administrator for full access.', 'mozzy-assistance'), '', ['response' => 400]);
    $grants = [];
    $posted = isset($_POST['administrators']) && is_array($_POST['administrators']) ? wp_unslash($_POST['administrators']) : [];
    foreach ($posted as $id => $sections) {
        $id = absint($id);
        if ($id === $owner || !in_array($id, array_map('intval', $eligible), true) || !is_array($sections)) continue;
        $sections = array_values(array_unique(array_intersect(array_filter($sections, 'is_string'), ['branding', 'backups', 'tuner'])));
        if ($sections) $grants[$id] = $sections;
    }
    update_option('mozzy_assistance_access', ['owner' => $owner, 'administrators' => $grants], false);
    $target = mozzy_assistance_access_allowed('owner') ? admin_url('admin.php?page=mozzy-assistance-access&saved=1') : admin_url();
    wp_safe_redirect($target);
    exit;
});
