<?php

/**
 * Remove Mozzy Assistance data owned by this WordPress installation.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

// WordPress executes uninstall.php in global scope; every variable below is Mozzy-prefixed.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$mozzy_backup_job = (array) get_option('mozzy_assistance_backup_job', []);
$mozzy_restore_job = (array) get_option('mozzy_assistance_restore_job', []);
$mozzy_recovery_job = (array) get_option('mozzy_assistance_recovery_job', []);
$mozzy_uploads = wp_upload_dir(null, false);
$mozzy_backup_directories = [];
if (is_array($mozzy_uploads) && empty($mozzy_uploads['error']) && ! empty($mozzy_uploads['basedir'])) {
    $mozzy_backup_directories[] = realpath(trailingslashit($mozzy_uploads['basedir']).'mozzy-assistance/backups');
}
// Read-only compatibility for unfinished jobs created by versions through 3.1.0.
$mozzy_backup_directories[] = realpath(WP_CONTENT_DIR.'/mozzy-backups');
$mozzy_backup_directories = array_values(array_unique(array_filter($mozzy_backup_directories)));
foreach ($mozzy_backup_directories as $mozzy_backup_directory) {
    foreach (['database_path', 'manifest_path', 'zip_path', 'encrypted_path'] as $mozzy_backup_path_key) {
        $mozzy_backup_path = ! empty($mozzy_backup_job[$mozzy_backup_path_key]) ? realpath($mozzy_backup_job[$mozzy_backup_path_key]) : false;
        if ($mozzy_backup_path !== false && dirname($mozzy_backup_path) === $mozzy_backup_directory && is_file($mozzy_backup_path)) {
            wp_delete_file($mozzy_backup_path);
        }
    }
    foreach (['part_path', 'chunk_path'] as $mozzy_recovery_path_key) {
        $mozzy_recovery_path = ! empty($mozzy_recovery_job[$mozzy_recovery_path_key]) ? realpath($mozzy_recovery_job[$mozzy_recovery_path_key]) : false;
        if ($mozzy_recovery_path !== false && dirname($mozzy_recovery_path) === $mozzy_backup_directory && is_file($mozzy_recovery_path)) {
            wp_delete_file($mozzy_recovery_path);
        }
    }
    foreach (['database_path', 'state_path', 'decrypted_path'] as $mozzy_restore_path_key) {
        $mozzy_restore_path = ! empty($mozzy_restore_job[$mozzy_restore_path_key]) ? realpath($mozzy_restore_job[$mozzy_restore_path_key]) : false;
        if ($mozzy_restore_path !== false && dirname($mozzy_restore_path) === $mozzy_backup_directory && is_file($mozzy_restore_path)) {
            wp_delete_file($mozzy_restore_path);
        }
    }
}

wp_clear_scheduled_hook('mozzy_assistance_heartbeat');
wp_clear_scheduled_hook('mozzy_assistance_inventory');
wp_clear_scheduled_hook('mozzy_assistance_inventory_refresh');
wp_clear_scheduled_hook('mozzy_assistance_backup');
wp_clear_scheduled_hook('mozzy_assistance_managed_backup');
wp_clear_scheduled_hook('mozzy_assistance_backup_process');
wp_clear_scheduled_hook('mozzy_assistance_restore_process');
wp_clear_scheduled_hook('mozzy_assistance_protected_update_process');
wp_clear_scheduled_hook('mozzy_assistance_recovery_process');

delete_option('mozzy_assistance_settings');
delete_option('mozzy_assistance_connection_check');
delete_option('mozzy_assistance_branding');
delete_option('mozzy_assistance_access');
delete_option('mozzy_assistance_last_inventory_sync');
delete_option('mozzy_assistance_last_successful_upload');
delete_option('mozzy_assistance_last_inventory_command');
delete_option('mozzy_assistance_inventory_lock_scan');
delete_option('mozzy_assistance_inventory_lock_wakeup');
delete_option('mozzy_assistance_inventory_wakeup_seen');
delete_option('mozzy_assistance_backup_settings');
delete_option('mozzy_assistance_backup_status');
delete_option('mozzy_assistance_backup_managed_policy');
delete_option('mozzy_assistance_backup_last_reported_at');
delete_option('mozzy_assistance_last_backup_command');
delete_option('mozzy_assistance_last_maintenance_command');
delete_option('mozzy_assistance_last_rollback_command');
delete_option('mozzy_assistance_backup_history');
delete_option('mozzy_assistance_backup_lock');
delete_option('mozzy_assistance_backup_job');
delete_option('mozzy_assistance_backup_keyring');
delete_option('mozzy_assistance_restore_job');
delete_option('mozzy_assistance_restore_request');
delete_option('mozzy_assistance_restore_status');
delete_option('mozzy_assistance_protected_update_job');
delete_option('mozzy_assistance_protected_update_status');
delete_option('mozzy_assistance_recovery_job');
delete_option('mozzy_assistance_recovery_process_lock');
delete_option('mozzy_assistance_recovery_status');
delete_option('mozzy_assistance_remote_backup_catalog');

delete_option('mozzy_assistance_backup_size_last');
delete_option('mozzy_assistance_backup_diagnostics');
delete_transient('mozzy_assistance_backup_size_cache');
delete_transient('mozzy_assistance_backup_size_scan');

wp_clear_scheduled_hook('mozzy_assistance_backup_size_refresh');
delete_option('mozzy_assistance_backup_size_dirty');

delete_metadata('user', 0, 'mozzy_show_backup_diagnostics', '', true);
