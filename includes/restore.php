<?php
/**
 * Guarded, resumable restore workflow for verified Geckada backup archives.
 */
defined('ABSPATH') || exit;
require_once __DIR__.'/zip.php';
require_once __DIR__.'/restore-connection.php';
require_once __DIR__.'/restore-health.php';

// Native streams and atomic moves are required for resumable, crash-safe restores.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.rename_rename
// Exception messages are internal restore failures and are escaped when rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

function mozzy_assistance_restore_directory()
{
    return mozzy_assistance_backup_directory();
}

function mozzy_assistance_restore_job()
{
    $job = get_option('mozzy_assistance_restore_job', null);
    if (is_array($job) && ! empty($job['id'])) {
        return $job;
    }

    $states = glob(mozzy_assistance_restore_directory().'/.restore-*.state.json');
    if (! is_array($states) || $states === []) {
        return null;
    }
    usort($states, function ($first, $second) {
        return filemtime($second) - filemtime($first);
    });
    foreach ($states as $state_path) {
        $state = json_decode((string) file_get_contents($state_path), true);
        if (is_array($state) && ! empty($state['id'])) {
            return $state;
        }
    }

    return null;
}

function mozzy_assistance_restore_job_save($job)
{
    $job['updated_at'] = time();
    $state_path = $job['state_path'];
    $temporary = $state_path.'.tmp';
    $encoded = wp_json_encode($job);
    if (! is_string($encoded) || file_put_contents($temporary, $encoded, LOCK_EX) === false || ! rename($temporary, $state_path)) {
        if (file_exists($temporary)) {
            wp_delete_file($temporary);
        }
        throw new RuntimeException('The restore checkpoint could not be saved safely.');
    }
    @chmod($state_path, 0600);
    update_option('mozzy_assistance_restore_job', $job, false);
}

function mozzy_assistance_restore_schedule($delay = 1)
{
    if (! wp_next_scheduled('mozzy_assistance_restore_process')) {
        wp_schedule_single_event(time() + max(1, (int) $delay), 'mozzy_assistance_restore_process');
    }
}

function mozzy_assistance_restore_progress($job)
{
    if ($job['phase'] === 'set_stage') { return 5 + (int) (45 * $job['set_index'] / max(1, count($job['set_manifest']['parts']))); }
    if ($job['phase'] === 'set_files') { return 50 + (int) (25 * $job['set_inventory_offset'] / max(1, $job['set_inventory_bytes'])); }
    if ($job['phase'] === 'decrypt') {
        return 2 + (int) floor(min(1, ((int) ($job['decrypt_plaintext_bytes'] ?? 0)) / max(1, (int) ($job['decrypt_plaintext_size'] ?? 0))) * 11);
    }
    if ($job['phase'] === 'staging') {
        $database_size = max(1, (int) ($job['database_uncompressed_size'] ?? 0));

        return 13 + (int) floor(min(1, ((int) ($job['stage_offset'] ?? 0)) / $database_size) * 7);
    }
    if ($job['phase'] === 'files') {
        return 20 + (int) floor(min(1, ((int) ($job['zip_index'] ?? 0)) / max(1, (int) $job['zip_entries'])) * 55);
    }
    if ($job['phase'] === 'database') {
        $database_size = ! empty($job['database_path']) && file_exists($job['database_path']) ? filesize($job['database_path']) : 0;

        return 75 + (int) floor(min(1, ((int) ($job['database_offset'] ?? 0)) / max(1, $database_size)) * 20);
    }
    if ($job['phase'] === 'health') {
        return 98;
    }

    return 1;
}

function mozzy_assistance_restore_message($job)
{
    if ($job['phase'] === 'set_stage') { return 'Verifying and staging backup part '.($job['set_index'] + 1).' of '.count($job['set_manifest']['parts']).'…'; }
    if ($job['phase'] === 'set_files') { return 'Restoring verified files… '.number_format_i18n($job['files_restored']).' complete.'; }
    if ($job['phase'] === 'decrypt') {
        return 'Authenticating and decrypting the selected backup in resumable chunks…';
    }
    if ($job['phase'] === 'staging') {
        return 'Validating the selected backup and staging its database export…';
    }
    if ($job['phase'] === 'files') {
        return 'Restoring site files… '.number_format_i18n((int) ($job['files_restored'] ?? 0)).' complete.';
    }
    if ($job['phase'] === 'database') {
        return 'Restoring the WordPress database in checkpointed statements…';
    }
    if ($job['phase'] === 'health') {
        return 'Running post-restore database and filesystem health checks…';
    }

    return 'Preparing the guided restore…';
}

function mozzy_assistance_restore_status($state, $message, $extra = [])
{
    update_option('mozzy_assistance_restore_status', array_merge([
        'state' => sanitize_key($state),
        'message' => sanitize_text_field($message),
        'updated_at' => time(),
    ], $extra), false);
}

function mozzy_assistance_restore_autopilot_status($context, $state, $message, $progress)
{
    $command_id = sanitize_text_field($context['autopilot_command_id'] ?? '');
    if ($command_id === '' || empty($context['autopilot_rollback']) || ! function_exists('mozzy_assistance_protected_update_status')) {
        return;
    }

    mozzy_assistance_protected_update_status($state, $message, [
        'progress' => max(0, min(100, (int) $progress)),
        'backup_filename' => sanitize_file_name($context['source_filename'] ?? ''),
        'command_id' => $command_id,
    ]);
}

function mozzy_assistance_restore_publish($job, $state = 'running')
{
    mozzy_assistance_restore_status($state, mozzy_assistance_restore_message($job), [
        'job_id' => $job['id'],
        'phase' => $job['phase'],
        'progress' => mozzy_assistance_restore_progress($job),
        'source_filename' => $job['source_filename'],
        'pre_restore_filename' => $job['pre_restore_filename'],
        'files_restored' => (int) ($job['files_restored'] ?? 0),
    ]);
    mozzy_assistance_restore_autopilot_status(
        $job,
        in_array($job['phase'], ['decrypt', 'staging', 'set_stage'], true) ? 'rollback_preparing' : 'rollback_running',
        mozzy_assistance_restore_message($job),
        mozzy_assistance_restore_progress($job),
    );
}

function mozzy_assistance_restore_history_item($filename)
{
    foreach ((array) get_option('mozzy_assistance_backup_history', []) as $item) {
        if (is_array($item) && isset($item['filename']) && hash_equals((string) $item['filename'], (string) $filename)) {
            return $item;
        }
    }

    return null;
}

function mozzy_assistance_restore_archive_path($filename)
{
    if (function_exists('mozzy_assistance_backup_existing_file')) {
        return mozzy_assistance_backup_existing_file($filename);
    }

    $directory = realpath(mozzy_assistance_restore_directory());
    $filename = sanitize_file_name($filename);
    $path = $directory !== false && $filename !== '' ? realpath($directory.'/'.$filename) : false;

    return $path !== false && dirname($path) === $directory && is_file($path) && is_readable($path) ? $path : false;
}

function mozzy_assistance_restore_validate_archive($filename, $expected_checksum)
{
    $path = mozzy_assistance_restore_archive_path($filename);
    if ($path === false) {
        return new WP_Error('mozzy_restore_missing', 'The selected local backup is no longer available.');
    }
    $checksum = hash_file('sha256', $path);
    if (! is_string($checksum) || ! is_string($expected_checksum) || $expected_checksum === '' || ! hash_equals($expected_checksum, $checksum)) {
        return new WP_Error('mozzy_restore_checksum', 'The selected backup failed its SHA-256 integrity check.');
    }
    $magic = defined('MOZZY_ASSISTANCE_ENCRYPTION_MAGIC')
        ? file_get_contents($path, false, null, 0, strlen(MOZZY_ASSISTANCE_ENCRYPTION_MAGIC))
        : '';
    if (defined('MOZZY_ASSISTANCE_ENCRYPTION_MAGIC') && $magic === MOZZY_ASSISTANCE_ENCRYPTION_MAGIC && function_exists('mozzy_assistance_encryption_header')) {
        $inspection = mozzy_assistance_encryption_header($path, true);
        if (is_wp_error($inspection)) {
            return $inspection;
        }

        return [
            'path' => $path,
            'manifest' => ['site_hash' => $inspection['header']['site_hash']],
            'sha256' => $checksum,
            'encrypted' => true,
            'encryption' => $inspection,
        ];
    }
    $zip = mozzy_assistance_zip_archive();
    if ($zip->open($path, MOZZY_ZIP_CHECKCONS) !== true || $zip->locateName('mozzy-backup.json') === false) {
        return new WP_Error('mozzy_restore_archive', 'The selected backup is damaged or is not a Geckada backup archive.');
    }
    $manifest = json_decode((string) $zip->getFromName('mozzy-backup.json'), true);
    $zip->close();
    if (! is_array($manifest) || empty($manifest['site_url'])) {
        return new WP_Error('mozzy_restore_manifest', 'The selected backup has an incomplete restore manifest.');
    }
    if (($manifest['format'] ?? '') === 'mozzy-backup-part') { return new WP_Error('mozzy_restore_part', 'Select the backup set manifest, not an individual part.'); }
    $source_host = wp_parse_url($manifest['site_url'], PHP_URL_HOST);
    $current_host = wp_parse_url(home_url('/'), PHP_URL_HOST);
    if (! is_string($source_host) || ! is_string($current_host) || strtolower($source_host) !== strtolower($current_host)) {
        return new WP_Error('mozzy_restore_site', 'This backup belongs to a different website and cannot be restored here.');
    }

    if (($manifest['format'] ?? '') === 'mozzy-backup-set') {
        try { mozzy_assistance_set_manifest($manifest); } catch (Throwable $error) { return new WP_Error('mozzy_restore_manifest', $error->getMessage()); }
    }
    return ['path' => $path, 'manifest' => $manifest, 'sha256' => $checksum, 'encrypted' => false];
}

function mozzy_assistance_restore_job_cleanup($job)
{
    if (! empty($job['set_manifest'])) { mozzy_assistance_set_cleanup_restore($job); }
    $directory = realpath(mozzy_assistance_restore_directory());
    if ($directory !== false) {
        foreach (['database_path', 'state_path', 'decrypted_path'] as $key) {
            $path = ! empty($job[$key]) ? realpath($job[$key]) : false;
            if ($path !== false && dirname($path) === $directory && is_file($path)) {
                wp_delete_file($path);
            }
        }
        foreach (glob($directory.'/.mozzy-restore-'.$job['id'].'-*.tmp') ?: [] as $temporary) {
            $path = realpath($temporary);
            if ($path !== false && dirname($path) === $directory && is_file($path)) {
                wp_delete_file($path);
            }
        }
    }
}

function mozzy_assistance_restore_end($job, $state, $message)
{
    if ($state === 'success' && empty($job['health_verified'])) throw new RuntimeException('Restored runtime verification is required before completing restoration.');
    if ($state === 'success' && function_exists('mozzy_assistance_backup_size_dirty')) { mozzy_assistance_backup_size_dirty(); }
    foreach ((array) ($job['preserved_options'] ?? []) as $option => $value) {
        if ($value === null) {
            delete_option($option);
        } else {
            update_option($option, $value, false);
        }
    }
    if ($state === 'success' && ! empty($job['options_stage_table'])) {
        global $wpdb;
        $table = $job['options_stage_table'];
        if (preg_match('/^[A-Za-z0-9_]+$/D', $table)) $wpdb->query('DROP TABLE IF EXISTS `'.$table.'`, `'.$table.'_old`');
    }
    mozzy_assistance_restore_job_cleanup($job);
    if (! empty($job['import_session'])) {
        $path = mozzy_assistance_import_directory($job['import_session']).'/state.json';
        $import_state = is_file($path) ? json_decode(file_get_contents($path), true) : null;
        if (is_array($import_state)) {
            if ($state === 'success') mozzy_assistance_import_cleanup($import_state);
            else { $import_state['phase'] = 'error'; mozzy_assistance_import_save($import_state); }
        }
    }
    $connection=['state'=>'blocked','message'=>'Finish restoration verification before reconnecting Geckada.'];
    if ($state === 'success') {
        mozzy_assistance_restore_reconcile_access($job);
        $connection=mozzy_assistance_restore_reconnect($job);
        mozzy_assistance_restore_remove_guard();
        wp_delete_file(mozzy_assistance_restore_directory().'/.restore-site.lock');
    }
    delete_option('mozzy_assistance_restore_job');
    delete_option('mozzy_assistance_restore_request');
    wp_clear_scheduled_hook('mozzy_assistance_restore_process');
    mozzy_assistance_restore_status($state, $message, [
        'progress' => $state === 'success' ? 100 : mozzy_assistance_restore_progress($job),
        'source_filename' => $job['source_filename'],
        'pre_restore_filename' => $job['pre_restore_filename'],
        'connection_state' => $connection['state'], 'connection_message' => $connection['message'],
        'verified_at' => $state === 'success' ? time() : 0,
    ]);
    mozzy_assistance_restore_autopilot_status(
        $job,
        $state === 'success' ? 'rollback_success' : 'rollback_error',
        $message,
        $state === 'success' ? 100 : mozzy_assistance_restore_progress($job),
    );
    if ($state === 'success' && function_exists('mozzy_assistance_schedule_events')) {
        mozzy_assistance_schedule_events();
    }
    if ($state === 'error' && function_exists('mozzy_assistance_send')) {
        mozzy_assistance_send([
            'event' => 'application_error',
            'title' => 'Guided WordPress restore failed',
            'message' => sanitize_text_field($message),
            'severity' => 'critical',
            'fingerprint' => 'wordpress-guided-restore-'.sha1((string) ($job['id'] ?? '').'|'.$message),
        ]);
    }
}

function mozzy_assistance_restore_create_job($request, $pre_restore_filename)
{
    $import_state = null;
    if (! empty($request['import_session'])) {
        $state_path = mozzy_assistance_import_directory($request['import_session']).'/state.json';
        $import_state = is_file($state_path) && ! is_link($state_path) ? json_decode(file_get_contents($state_path), true) : null;
        $path = mozzy_assistance_import_directory($request['import_session']).'/'.$request['source_filename'];
        if (! is_array($import_state) || $import_state['phase'] !== 'started' || $import_state['owner'] !== $request['requested_by'] || $import_state['filename'] !== $request['source_filename'] || ! is_file($path) || is_link($path) || ! hash_equals($request['source_sha256'], hash_file('sha256', $path)) || $import_state['target_url'] !== rtrim(home_url('/'), '/')) {
            $validation = new WP_Error('mozzy_import_changed', 'The prepared import is unavailable or has changed.');
        } else $validation = ['path'=>$path, 'manifest'=>$import_state['manifest'], 'sha256'=>$request['source_sha256']];
    } else {
        $validation = mozzy_assistance_restore_validate_archive($request['source_filename'], $request['source_sha256']);
    }
    if (is_wp_error($validation)) {
        mozzy_assistance_restore_status('error', $validation->get_error_message());
        mozzy_assistance_restore_autopilot_status($request, 'rollback_error', $validation->get_error_message(), 1);
        if(!is_file(mozzy_assistance_restore_directory().'/.restore-site.lock'))mozzy_assistance_restore_remove_guard();
        delete_option('mozzy_assistance_restore_request');

        return $validation;
    }

    $id = wp_generate_password(20, false, false);
    $directory = mozzy_assistance_restore_directory();
    $encrypted = ! empty($validation['encrypted']);
    $database_index = false;
    $database_stat = false;
    $entries = 0;
    if (! $encrypted && ! $import_state) {
        $zip = mozzy_assistance_zip_archive();
        if ($zip->open($validation['path']) !== true) {
            $error = new WP_Error('mozzy_restore_archive', 'The selected backup could not be opened for staging.');
            mozzy_assistance_restore_autopilot_status($request, 'rollback_error', $error->get_error_message(), 1);
            delete_option('mozzy_assistance_restore_request');

            return $error;
        }
        $database_index = $zip->locateName('database.sql');
        $database_stat = $database_index !== false ? $zip->statIndex($database_index) : false;
        $entries = $zip->numFiles;
        $zip->close();
    }
    $job = [
        'id' => $id,
        'phase' => $encrypted ? 'decrypt' : 'staging',
        'started_at' => time(),
        'updated_at' => time(),
        'attempts' => 0,
        'cancel_requested' => false,
        'source_filename' => $request['source_filename'],
        'source_path' => $validation['path'],
        'source_sha256' => $request['source_sha256'],
        'source_encrypted' => $encrypted,
        'decrypted_path' => $encrypted ? $directory.'/.restore-'.$id.'-decrypted.zip' : '',
        'decrypt_plaintext_size' => $encrypted ? (int) $validation['encryption']['header']['plaintext_size'] : 0,
        'pre_restore_filename' => $pre_restore_filename,
        'target_url' => $request['target_url'] ?? rtrim(home_url('/'),'/'),
        'source_site_url' => $validation['manifest']['site_url'] ?? '',
        'connector_before' => $request['connector_before'] ?? (array)get_option('mozzy_assistance_settings',[]),
        'state_path' => $directory.'/.restore-'.$id.'.state.json',
        'database_path' => $directory.'/.restore-'.$id.'.sql',
        'database_present' => $database_index !== false,
        'database_uncompressed_size' => is_array($database_stat) ? (int) ($database_stat['size'] ?? 0) : 0,
        'stage_offset' => 0,
        'database_bytes' => 0,
        'database_offset' => 0,
        'zip_entries' => $entries,
        'zip_index' => 0,
        'files_restored' => 0,
        'skipped_files' => [],
        'autopilot_rollback' => ! empty($request['autopilot_rollback']),
        'autopilot_command_id' => sanitize_text_field($request['autopilot_command_id'] ?? ''),
        'preserved_options' => [
            // A database snapshot contains the backup worker that created it.
            // Never resurrect that obsolete worker after restoring the snapshot.
            'mozzy_assistance_backup_job' => null,
            'mozzy_assistance_backup_lock' => null,
            'mozzy_assistance_backup_cancel_request' => null,
            'mozzy_assistance_settings' => get_option('mozzy_assistance_settings', null),
            'mozzy_assistance_backup_settings' => get_option('mozzy_assistance_backup_settings', null),
            'mozzy_assistance_backup_history' => get_option('mozzy_assistance_backup_history', []),
            'mozzy_assistance_backup_status' => get_option('mozzy_assistance_backup_status', null),
            'mozzy_assistance_backup_diagnostics' => get_option('mozzy_assistance_backup_diagnostics', null),
            'mozzy_assistance_restore_sources' => get_option('mozzy_assistance_restore_sources', null),
            'mozzy_assistance_restore_poll' => get_option('mozzy_assistance_restore_poll', null),
            'mozzy_assistance_backup_keyring' => get_option('mozzy_assistance_backup_keyring', null),
            'mozzy_assistance_last_inventory_sync' => get_option('mozzy_assistance_last_inventory_sync', null),
            'mozzy_assistance_last_rollback_command' => get_option('mozzy_assistance_last_rollback_command', null),
        ],
    ];
    if (! $encrypted && ! $job['database_present']) {
        $job['phase'] = 'files';
    }
    if (! $encrypted && ! $import_state && ($validation['manifest']['format'] ?? '') === 'mozzy-backup-set') { mozzy_assistance_set_bootstrap_restore($job, $validation['manifest']); }
    if ($import_state) {
        $job = array_merge($job, $import_state['preview']);
        $job['state_path'] = $directory.'/.restore-'.$job['id'].'.state.json';
        $job['import_session'] = $import_state['id'];
        foreach (['mozzy_assistance_recovery_job','mozzy_assistance_remote_backup_catalog','mozzy_assistance_protected_update_job'] as $option) $job['preserved_options'][$option] = null;
        $job['preserved_options']['home'] = $import_state['context']['target_url'];
        $job['preserved_options']['siteurl'] = $import_state['context']['target_wordpress_url'];
    }
    mozzy_assistance_restore_install_guard();
    $paused=(array)($job['preserved_options']['mozzy_assistance_settings']??[]);$paused['enabled']='no';
    $job['preserved_options']['mozzy_assistance_settings']=$paused;
    update_option('mozzy_assistance_settings',$paused,false);
    mozzy_assistance_restore_job_save($job);
    mozzy_assistance_restore_publish($job);
    mozzy_assistance_restore_schedule(1);
    update_option('mozzy_assistance_restore_request', array_merge($request, [
        'state' => 'restoring',
        'pre_restore_filename' => $pre_restore_filename,
        'restore_job_id' => $id,
    ]), false);

    return $job;
}

function mozzy_assistance_restore_after_prebackup($state, $backup_job, $message)
{
    $request = get_option('mozzy_assistance_restore_request', null);
    if (! is_array($request) || ($request['state'] ?? '') !== 'awaiting_prebackup' || ($request['backup_job_id'] ?? '') !== ($backup_job['id'] ?? '')) {
        return;
    }
    if(($backup_job['context']['recovery_local_safety']??'')==='yes'){
        try {if($state!=='success')throw new RuntimeException('The local safety backup did not complete successfully.');mozzy_assistance_restore_verify_safety($backup_job);}
        catch(Throwable $error){$state='error';$message=$error->getMessage();}
    }
    if (! in_array($state, ['success', 'warning'], true)) {
        mozzy_assistance_restore_status('error', 'The restore was not started because its pre-restore backup failed: '.$message);
        mozzy_assistance_restore_autopilot_status(
            $request,
            'rollback_error',
            'Automatic rollback was not started because its failed-state safety backup failed: '.$message,
            1,
        );
        if(!is_file(mozzy_assistance_restore_directory().'/.restore-site.lock'))mozzy_assistance_restore_remove_guard();
        delete_option('mozzy_assistance_restore_request');

        return;
    }

    mozzy_assistance_restore_create_job($request, $backup_job['filename']);
}

function mozzy_assistance_restore_stage_step(&$job)
{
    if (mozzy_assistance_restore_archive_path($job['source_filename']) === false) {
        throw new RuntimeException('The verified restore source is no longer available.');
    }
    if (! $job['database_present']) {
        $job['phase'] = 'files';

        return;
    }

    $zip = mozzy_assistance_zip_archive();
    if ($zip->open($job['source_path']) !== true) {
        throw new RuntimeException('The verified backup could not be reopened for database staging.');
    }
    $source = $zip->getStream('database.sql');
    if (! is_resource($source)) {
        $zip->close();
        throw new RuntimeException('The backup database export could not be read.');
    }
    $remaining_skip = (int) $job['stage_offset'];
    while ($remaining_skip > 0) {
        $discarded = fread($source, min(1024 * 1024, $remaining_skip));
        if (! is_string($discarded) || $discarded === '') {
            fclose($source);
            $zip->close();
            throw new RuntimeException('The database staging checkpoint could not be resumed.');
        }
        $remaining_skip -= strlen($discarded);
    }

    $destination = fopen($job['database_path'], 'c+b');
    if (! is_resource($destination) || ! ftruncate($destination, (int) $job['database_bytes']) || fseek($destination, 0, SEEK_END) !== 0) {
        if (is_resource($destination)) {
            fclose($destination);
        }
        fclose($source);
        $zip->close();
        throw new RuntimeException('The staged database checkpoint could not be opened.');
    }

    $copied = 0;
    $limit = 4 * 1024 * 1024;
    while ($copied < $limit && ! feof($source)) {
        $chunk = fread($source, min(1024 * 1024, $limit - $copied));
        if (! is_string($chunk) || ($chunk === '' && ! feof($source))) {
            fclose($destination);
            fclose($source);
            $zip->close();
            throw new RuntimeException('Database staging was interrupted.');
        }
        if ($chunk !== '' && fwrite($destination, $chunk) !== strlen($chunk)) {
            fclose($destination);
            fclose($source);
            $zip->close();
            throw new RuntimeException('The staged database could not be written.');
        }
        $copied += strlen($chunk);
    }
    $complete = feof($source);
    fflush($destination);
    $job['stage_offset'] += $copied;
    $job['database_bytes'] = ftell($destination);
    fclose($destination);
    fclose($source);
    $zip->close();

    if ($complete) {
        @chmod($job['database_path'], 0600);
        $job['phase'] = 'files';
    }
}

function mozzy_assistance_restore_safe_relative_path($name)
{
    if (strpos($name, 'site/') !== 0) {
        return false;
    }
    $relative = substr($name, 5);
    if ($relative === '' || strpos($relative, "\0") !== false || substr($relative, -1) === '/') {
        return false;
    }
    $segments = explode('/', str_replace('\\', '/', $relative));
    if (in_array('..', $segments, true) || in_array('', $segments, true)) {
        return false;
    }

    return implode('/', $segments);
}

function mozzy_assistance_restore_file_is_protected($relative)
{
    $relative = ltrim(wp_normalize_path($relative), '/');
    $connector_root = defined('MOZZY_ASSISTANCE_DIR') && function_exists('mozzy_assistance_backup_root_relative_path') ? mozzy_assistance_backup_root_relative_path(MOZZY_ASSISTANCE_DIR) : 'wp-content/plugins/mozzy-assistance';
    if ($connector_root !== '' && ($relative === $connector_root || strpos($relative, $connector_root.'/') === 0)) return true;
    if ($relative === 'wp-content/mu-plugins/geckada-restore-guard.php' || (defined('WPMU_PLUGIN_DIR') && $relative === mozzy_assistance_backup_root_relative_path(WPMU_PLUGIN_DIR).'/geckada-restore-guard.php')) return true;
    if ($relative === 'wp-config.php'
        || $relative === 'wp-content/plugins/mozzy-assistance'
        || strpos($relative, 'wp-content/plugins/mozzy-assistance/') === 0) {
        return true;
    }

    // Whole-installation restores are rooted at ABSPATH. Convert both the current
    // WordPress uploads location and the legacy archive location to relative paths
    // so a restore can never overwrite its own source or safety backup.
    $root = rtrim(wp_normalize_path(ABSPATH), '/').'/';
    $storage_directories = function_exists('mozzy_assistance_backup_storage_directories')
        ? mozzy_assistance_backup_storage_directories()
        : [mozzy_assistance_restore_directory()];
    foreach ($storage_directories as $storage_directory) {
        $storage_directory = rtrim(wp_normalize_path($storage_directory), '/').'/';
        if (strpos($storage_directory, $root) !== 0) {
            continue;
        }
        $protected = trim(substr($storage_directory, strlen($root)), '/');
        if ($protected !== '' && ($relative === $protected || strpos($relative, rtrim($protected, '/').'/') === 0)) {
            return true;
        }
    }

    return false;
}

function mozzy_assistance_restore_target_has_symlink($relative)
{
    // A guided whole-installation restore intentionally targets paths beneath the
    // WordPress installation root; plugin_dir_path() cannot represent that root.
    $current = rtrim(wp_normalize_path(ABSPATH), '/');
    foreach (explode('/', wp_normalize_path($relative)) as $segment) {
        $current .= '/'.$segment;
        if (is_link($current)) {
            return true;
        }
    }

    return false;
}

function mozzy_assistance_restore_files_step(&$job)
{
    $zip = mozzy_assistance_zip_archive();
    if ($zip->open($job['source_path']) !== true) {
        throw new RuntimeException('The verified backup could not be opened for file restoration.');
    }
    // The archive stores paths relative to the WordPress installation root, so
    // ABSPATH is the canonical and portability-safe base for restoration.
    $root = wp_normalize_path(ABSPATH);
    $limit = 50;
    $processed = 0;

    while ($job['zip_index'] < $job['zip_entries'] && $processed < $limit) {
        $index = (int) $job['zip_index'];
        $job['zip_index']++;
        $processed++;
        $stat = $zip->statIndex($index);
        $name = is_array($stat) ? ($stat['name'] ?? '') : '';
        $relative = mozzy_assistance_restore_safe_relative_path($name);
        if ($relative === false) {
            continue;
        }
        if (mozzy_assistance_restore_file_is_protected($relative)) {
            $job['skipped_files'][] = $relative;
            $job['skipped_files'] = array_slice(array_unique($job['skipped_files']), -20);
            continue;
        }
        if (mozzy_assistance_restore_target_has_symlink($relative)) {
            $job['skipped_files'][] = $relative.' (symbolic link)';
            $job['skipped_files'] = array_slice(array_unique($job['skipped_files']), -20);
            continue;
        }

        $target = wp_normalize_path($root.$relative);
        if (strpos($target, $root) !== 0 || ! wp_mkdir_p(dirname($target))) {
            $zip->close();
            throw new RuntimeException('A restore destination could not be prepared: '.$relative);
        }
        $source = $zip->getStream($name);
        if (! is_resource($source)) {
            $zip->close();
            throw new RuntimeException('A backup file could not be opened: '.$relative);
        }
        $temporary = dirname($target).'/.mozzy-restore-'.$job['id'].'-'.sha1($relative).'.tmp';
        if (file_exists($temporary) && is_file($temporary)) {
            wp_delete_file($temporary);
        }
        $destination = fopen($temporary, 'wb');
        if (! is_resource($destination)) {
            fclose($source);
            $zip->close();
            throw new RuntimeException('A temporary restore file could not be created: '.$relative);
        }
        $copied = stream_copy_to_stream($source, $destination);
        fclose($source);
        fclose($destination);
        // Guided restore intentionally replaces a verified WordPress file under the installation root.
        // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected
        if ($copied === false || ! rename($temporary, $target)) {
            if (file_exists($temporary)) {
                wp_delete_file($temporary);
            }
            $zip->close();
            throw new RuntimeException('A restored file could not be installed atomically: '.$relative);
        }
        @chmod($target, 0644);
        $job['files_restored']++;
    }
    $zip->close();

    if ($job['zip_index'] >= $job['zip_entries']) {
        $job['phase'] = $job['database_present'] ? 'database' : 'health';
    }
}

/** Keep WordPress operational while replacing an imported options table. */
function mozzy_assistance_restore_swap_options(&$job)
{
    global $wpdb;
    if (empty($job['options_stage_table']) || ! empty($job['options_swapped'])) return;
    $stage = $job['options_stage_table']; $old = $stage.'_old'; $live = $wpdb->options;
    $already_swapped = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $old));
    if (!$already_swapped) {mozzy_assistance_restore_capture_connection($job,$stage);mozzy_assistance_restore_capture_access($job,$stage);}
    if (! $already_swapped && $wpdb->query("RENAME TABLE `{$live}` TO `{$old}`, `{$stage}` TO `{$live}`") === false) throw new RuntimeException('The prepared options table could not be installed atomically.');
    $job['options_swapped'] = true;
    if (function_exists('wp_cache_flush')) wp_cache_flush();
    foreach ((array) ($job['preserved_options'] ?? []) as $name => $value) {
        if ($value === null) delete_option($name); else update_option($name, $value, false);
    }
    mozzy_assistance_restore_job_save($job);
}

function mozzy_assistance_restore_database_step(&$job)
{
    global $wpdb;
    $previous_suppression = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : null;
    try {
    // Restore statements must affect the live database and must not be cached.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    if ($wpdb->query('SET FOREIGN_KEY_CHECKS=0') === false) {
        throw new RuntimeException('Foreign-key checks could not be suspended for the database restore batch.');
    }
    $handle = fopen($job['database_path'], 'rb');
    if (! is_resource($handle) || fseek($handle, (int) $job['database_offset']) !== 0) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        throw new RuntimeException('The staged database restore checkpoint could not be opened.');
    }

    $executed = 0;
    while ($executed < 100) {
        $statement = '';
        while (($line = fgets($handle)) !== false) {
            if ($statement === '' && (trim($line) === '' || strpos(ltrim($line), '--') === 0)) {
                $job['database_offset'] = ftell($handle);
                continue;
            }
            $statement .= $line;
            if (preg_match('/;\s*$/', $line)) {
                break;
            }
        }
        if (trim($statement) === '') {
            if (! empty($job['import_session'])) mozzy_assistance_restore_swap_options($job);
            elseif(!empty($job['source_site_url'])||!empty($job['set_manifest']['site_url'])) {mozzy_assistance_restore_capture_connection($job,$wpdb->options);mozzy_assistance_restore_capture_access($job,$wpdb->options);}
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
            $job['phase'] = 'health';
            foreach ((array) ($job['preserved_options'] ?? []) as $option => $value) {
                if ($value === null) {
                    delete_option($option);
                } else {
                    update_option($option, $value, false);
                }
            }
            break;
        }
        if (! empty($job['import_session']) && preg_match('/^(?:DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO|REPLACE INTO) `([A-Za-z0-9_]+)`/', $statement, $table_match)) {
            if ($table_match[1] === $wpdb->options) {
                if (empty($job['options_stage_table'])) $job['options_stage_table'] = substr($wpdb->prefix, 0, 20).'geckada_restore_'.substr(hash('sha256', $job['id']), 0, 12);
                $statement = preg_replace('/`'.preg_quote($wpdb->options, '/').'`/', '`'.$job['options_stage_table'].'`', $statement, 1);
            } else mozzy_assistance_restore_swap_options($job);
        }
        // WordPress can recreate options between batches. Restore the archived row
        // on either a primary or unique-key collision, including changed option IDs.
        $statement = preg_replace('/^INSERT INTO /', 'REPLACE INTO ', $statement, 1);
        // Statements come from a verified, same-site Geckada archive selected by an administrator.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($wpdb->query($statement) === false) {
            fclose($handle);
            throw new RuntimeException('A database restore statement failed: '.substr(sanitize_text_field($wpdb->last_error), 0, 500));
        }
        $job['database_offset'] = ftell($handle);
        $executed++;
        // The database restore can replace wp_options. The filesystem state is
        // authoritative, while this mirror keeps normal WordPress lookups fast.
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        mozzy_assistance_restore_job_save($job);
    }
    fclose($handle);
    } finally {
        if ($previous_suppression !== null) $wpdb->suppress_errors($previous_suppression);
    }
}

function mozzy_assistance_restore_health_step(&$job)
{
    global $wpdb;
    // A live database probe is required after a restore.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $database_ok = (string) $wpdb->get_var('SELECT 1') === '1' && (string) get_option('siteurl', '') !== '';
    $files_ok = is_file(ABSPATH.'index.php') && is_file(ABSPATH.'wp-settings.php') && is_readable(WP_CONTENT_DIR);
    if (! $database_ok || ! $files_ok) {
        throw new RuntimeException('Post-restore health checks failed. Use the pre-restore backup '.$job['pre_restore_filename'].' for recovery.');
    }
    if (function_exists('wp_cache_flush')) {
        wp_cache_flush();
    }
    if (function_exists('flush_rewrite_rules')) {
        flush_rewrite_rules(false);
    }

    mozzy_assistance_restore_verify_structure($job);
    if (!mozzy_assistance_restore_runtime_probe($job)) return;
    $job['health_verified']=true;
    mozzy_assistance_restore_job_save($job);
    mozzy_assistance_restore_end(
        $job,
        'success',
        'Restore verified: database, files, frontend, login and REST API checks passed.'
    );
}

function mozzy_assistance_restore_process()
{
    $lock = fopen(mozzy_assistance_restore_directory().'/.restore-worker.lock', 'c');
    if (! $lock) { return; }
    if (! flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return; }
    try {
        if (function_exists('wp_cache_delete')) { wp_cache_delete('mozzy_assistance_restore_job', 'options'); }
        mozzy_assistance_restore_process_locked();
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function mozzy_assistance_restore_process_locked()
{
    $job = mozzy_assistance_restore_job();
    if (! $job) {
        return;
    }
    if (! empty($job['cancel_requested']) && in_array($job['phase'], ['decrypt', 'staging', 'set_stage'], true)) {
        mozzy_assistance_restore_end($job, 'cancelled', 'Restore cancelled before any site files or database records were changed.');

        return;
    }

    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        // The resumable worker limits itself to one short batch below.
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        // Respect the host execution limit; restore steps are bounded.
    }
    if (! empty($job['set_manifest'])) {
        $key = hash('sha256', wp_json_encode([$job['phase'], $job['set_index'], $job['set_record'], $job['set_decrypt']['decrypt_encrypted_offset'] ?? 0, $job['set_inventory_offset'], $job['set_copy_offset'] ?? 0, $job['database_offset'], $job['health_index'] ?? 0]));
        $job['set_attempts'] = ($job['set_checkpoint'] ?? '') === $key ? (int) ($job['set_attempts'] ?? 0) + 1 : 1;
        $job['set_checkpoint'] = $key;
        if ($job['set_attempts'] > 3) { mozzy_assistance_restore_end($job, 'error', 'Restore stopped: the same checkpoint could not finish after three attempts. Check the source parts, disk space and PHP errors.'); return; }
        mozzy_assistance_restore_job_save($job);
    }
    $checkpoint = $job;
    try {
        // Keep a failed replacement private even after the worker exhausts retries.
        if (in_array($job['phase'], ['files', 'set_files', 'database', 'health'], true)) {
            $hold = mozzy_assistance_restore_directory().'/.restore-site.lock';
            if (file_put_contents($hold, 'Restore pending verification', LOCK_EX) === false) throw new RuntimeException('The restore maintenance lock could not be saved.');
            @chmod($hold, 0600);
        }
        if ($job['phase'] === 'set_stage') {
            mozzy_assistance_set_stage_step($job);
        } elseif ($job['phase'] === 'set_files') {
            mozzy_assistance_set_restore_files_step($job);
        } elseif ($job['phase'] === 'decrypt') {
            mozzy_assistance_archive_decrypt_step($job);
        } elseif ($job['phase'] === 'staging') {
            mozzy_assistance_restore_stage_step($job);
        } elseif ($job['phase'] === 'files') {
            mozzy_assistance_restore_files_step($job);
        } elseif ($job['phase'] === 'database') {
            mozzy_assistance_restore_database_step($job);
        } elseif ($job['phase'] === 'health') {
            mozzy_assistance_restore_health_step($job);

            return;
        } else {
            throw new RuntimeException('The restore entered an unknown stage.');
        }

        $job['attempts'] = 0;
        mozzy_assistance_restore_job_save($job);
        mozzy_assistance_restore_publish($job);
        mozzy_assistance_restore_schedule();
    } catch (Throwable $exception) {
        $latest = mozzy_assistance_restore_job();
        $job = is_array($latest) && ($latest['id'] ?? '') === ($checkpoint['id'] ?? '') ? $latest : $checkpoint;
        $job['attempts'] = ((int) ($job['attempts'] ?? 0)) + 1;
        $job['last_error'] = sanitize_text_field($exception->getMessage());
        if ($job['attempts'] >= 3) {
            mozzy_assistance_restore_end(
                $job,
                'error',
                'Restore stopped after three failed attempts. The site may be partially restored; use pre-restore backup '.$job['pre_restore_filename'].'. Error: '.$exception->getMessage()
            );

            return;
        }
        mozzy_assistance_restore_job_save($job);
        mozzy_assistance_restore_status('retrying', 'Restore step failed and will retry automatically: '.$exception->getMessage(), [
            'phase' => $job['phase'],
            'progress' => mozzy_assistance_restore_progress($job),
            'attempt' => $job['attempts'],
            'pre_restore_filename' => $job['pre_restore_filename'],
        ]);
        mozzy_assistance_restore_schedule(60);
    }
}

function mozzy_assistance_restore_recover_stalled_job()
{
    $job = mozzy_assistance_restore_job();
    if ($job && (int) ($job['updated_at'] ?? 0) < time() - 120 && ! wp_next_scheduled('mozzy_assistance_restore_process')) {
        mozzy_assistance_restore_schedule(1);
    }
}

/** Only the recovery screen and its authenticated/scoped progress requests stay available. */
function mozzy_assistance_restore_request_allowed($active = true)
{
    if (mozzy_assistance_restore_probe_allowed(mozzy_assistance_restore_job())) return true;
    if ((defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON)) return true;
    global $pagenow;
    $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? $_REQUEST['action'] : '';
    // The handler checks the short-lived restore capability, including after users are replaced.
    if ($pagenow === 'admin-ajax.php' && $action === 'mozzy_assistance_restore_progress') return true;
    if (! current_user_can('manage_options')) return false;
    // A stopped restore needs administrator access to start recovery from its safety backup.
    if (! $active && is_admin()) return true;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && $pagenow === 'admin.php'
        && in_array($_GET['page'] ?? '', ['geckada-restore', 'geckada-backups', 'mozzy-assistance-restore', 'mozzy-assistance-backups'], true)) return true;
    if ($pagenow === 'admin-post.php' && $action === 'mozzy_assistance_restore_job_action' && mozzy_assistance_access_allowed('restore')) return true;
    if ($pagenow !== 'admin-ajax.php' || ! mozzy_assistance_access_allowed('restore')) return false;
    if (in_array($action, ['mozzy_assistance_backup_progress', 'mozzy_assistance_backup_resume_batch'], true)) return true;
    return $action === 'mozzy_assistance_import' && in_array($_POST['operation'] ?? '', ['status', 'restore_status'], true);
}

function mozzy_assistance_restore_maintenance_response()
{
    $job = mozzy_assistance_restore_job();
    $pending = (array) get_option('mozzy_assistance_restore_request', []);
    $active = $job || in_array($pending['state'] ?? '', ['awaiting_prebackup', 'restoring'], true);
    if ((! $active && ! is_file(mozzy_assistance_restore_directory().'/.restore-site.lock'))
        || mozzy_assistance_restore_request_allowed($active)) return;

    // This early response runs before WordPress's normal cron dispatch hook.
    if ($active) {
        mozzy_assistance_restore_recover_stalled_job();
        if (function_exists('spawn_cron') && (! defined('DISABLE_WP_CRON') || ! DISABLE_WP_CRON)) spawn_cron();
    }
    status_header(503);
    header('Retry-After: 300');
    header('Cache-Control: no-store, max-age=0');
    wp_die(
        esc_html__('This website is being restored. Please try again shortly.', 'mozzy-assistance'),
        esc_html__('Restore in progress', 'mozzy-assistance'),
        ['response' => 503]
    );
}

add_action('mozzy_assistance_backup_job_finished', 'mozzy_assistance_restore_after_prebackup', 10, 3);
add_action('mozzy_assistance_restore_process', 'mozzy_assistance_restore_process');
add_action('init', 'mozzy_assistance_restore_recover_stalled_job');
add_action('init', 'mozzy_assistance_restore_maintenance_response', -1000);

add_action('admin_post_mozzy_assistance_restore_start', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to restore this website.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_restore_start');
    $filename = isset($_POST['backup_file']) ? sanitize_file_name(wp_unslash($_POST['backup_file'])) : '';
    $confirmation = isset($_POST['restore_confirmation']) ? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['restore_confirmation'])))) : '';
    if ($confirmation !== 'RESTORE') {
        mozzy_assistance_set_notice('error', 'Type RESTORE exactly to confirm this destructive operation.');
        mozzy_assistance_backup_redirect();
    }
    if (mozzy_assistance_restore_job() || mozzy_assistance_backup_job() || (function_exists('mozzy_assistance_protected_update_job') && mozzy_assistance_protected_update_job()) || (function_exists('mozzy_assistance_recovery_job') && mozzy_assistance_recovery_job())) {
        mozzy_assistance_set_notice('error', 'Wait for the current backup, recovery, restore, or protected update to finish.');
        mozzy_assistance_backup_redirect();
    }
    $history = mozzy_assistance_restore_history_item($filename);
    if (! is_array($history) || empty($history['sha256'])) {
        mozzy_assistance_set_notice('error', 'The selected backup does not have a verified local history record.');
        mozzy_assistance_backup_redirect();
    }
    $validation = mozzy_assistance_restore_validate_archive($filename, $history['sha256']);
    if (is_wp_error($validation)) {
        mozzy_assistance_set_notice('error', $validation->get_error_message());
        mozzy_assistance_backup_redirect();
    }

    $request = [
        'state' => 'awaiting_prebackup',
        'source_filename' => $filename,
        'source_sha256' => $history['sha256'],
        'requested_at' => time(),
        'requested_by' => get_current_user_id(),
    ];
    mozzy_assistance_restore_install_guard();
    mozzy_assistance_restore_pause_connection($request);
    update_option('mozzy_assistance_restore_request', $request, false);
    $backup = mozzy_assistance_backup_run([
        'purpose' => 'pre_restore',
        'recovery_local_safety' => 'yes',
        'restore_source' => $filename,
    ]);
    if (is_wp_error($backup)) {
        if(!is_file(mozzy_assistance_restore_directory().'/.restore-site.lock'))mozzy_assistance_restore_remove_guard();
        delete_option('mozzy_assistance_restore_request');
        mozzy_assistance_set_notice('error', 'Restore could not create its safety backup: '.$backup->get_error_message());
        mozzy_assistance_backup_redirect();
    }
    $request['backup_job_id'] = $backup['job_id'];
    update_option('mozzy_assistance_restore_request', $request, false);
    mozzy_assistance_restore_status('preparing', 'Creating and verifying a fresh pre-restore safety backup…', [
        'progress' => 1,
        'source_filename' => $filename,
    ]);
    mozzy_assistance_set_notice('success', 'Guided restore accepted. A fresh safety backup is running before any site data changes.');
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_restore_job_action', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage restores.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_restore_job_action');
    $job = mozzy_assistance_restore_job();
    $request = get_option('mozzy_assistance_restore_request', null);
    $action = isset($_POST['restore_job_action']) ? sanitize_key(wp_unslash($_POST['restore_job_action'])) : '';

    if ($job && $action === 'cancel' && in_array($job['phase'], ['decrypt', 'staging', 'set_stage'], true)) {
        $job['cancel_requested'] = true;
        mozzy_assistance_restore_job_save($job);
        wp_clear_scheduled_hook('mozzy_assistance_restore_process');
        mozzy_assistance_restore_process();
        mozzy_assistance_set_notice('success', 'Restore cancelled before destructive changes began.');
    } elseif ($job && $action === 'continue') {
        wp_clear_scheduled_hook('mozzy_assistance_restore_process');
        mozzy_assistance_restore_process();
        mozzy_assistance_set_notice('success', 'The restore completed another batch and will continue automatically.');
    } elseif (! $job && is_array($request) && ($request['state'] ?? '') === 'awaiting_prebackup' && $action === 'cancel') {
        delete_option('mozzy_assistance_restore_request');
        mozzy_assistance_restore_status('cancelled', 'Restore request cancelled. The safety backup may continue, but no restore will start.');
        mozzy_assistance_set_notice('success', 'Restore request cancelled before any site changes.');
    } else {
        mozzy_assistance_set_notice('error', 'This restore can no longer be cancelled safely.');
    }
    mozzy_assistance_backup_redirect();
});

function mozzy_assistance_restore_render($history)
{
    if (!mozzy_assistance_access_allowed('restore')) return;
    $job = mozzy_assistance_restore_job();
    $request = get_option('mozzy_assistance_restore_request', null);
    $status = (array) get_option('mozzy_assistance_restore_status', []);
    $active = is_array($job) || (is_array($request) && in_array($request['state'] ?? '', ['awaiting_prebackup', 'restoring'], true));
        $progress = is_array($job) ? mozzy_assistance_restore_progress($job) : (int) ($status['progress'] ?? 0);
        ?>
        <dialog id="mozzy-guided-restore-status" class="mozzy-assistance-restore-dialog" aria-labelledby="mozzy-guided-restore-title" data-guided-restore-modal data-active="<?php echo $active ? 'yes' : 'no'; ?>" data-restore-key="<?php echo esc_attr($request['source_filename'] ?? ($job['source_filename'] ?? ($status['source_filename'] ?? 'latest'))); ?>">
        <div class="mozzy-assistance-restore-status"<?php echo $active ? ' data-mozzy-auto-refresh' : ''; ?>>
            <header class="mozzy-guided-restore-heading"><h2 id="mozzy-guided-restore-title">Guided restore</h2><button type="button" class="mozzy-guided-restore-close" data-guided-restore-close aria-label="Close guided restore" autofocus><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
            <pre class="mozzy-guided-restore-code" role="status"><code><?php echo esc_html($status['message'] ?? ($active ? 'Preparing restore…' : 'No restore has run yet. Choose Restore beside a backup to begin.')); ?></code></pre>
            <?php if ($active) { ?><progress max="100" value="<?php echo esc_attr($progress); ?>" aria-label="Restore progress: <?php echo esc_attr($progress); ?> percent"></progress><small><?php echo esc_html($progress); ?>%<?php echo is_array($job) ? ' · '.esc_html(ucfirst($job['phase'])) : ' · Safety backup'; ?></small><?php } ?>
            <?php if ($active) { ?>
                <div class="mozzy-assistance-backup-actions">
                    <?php if (is_array($job)) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_restore_job_action"><input type="hidden" name="restore_job_action" value="continue"><?php wp_nonce_field('mozzy_assistance_restore_job_action'); ?><button class="button button-secondary" type="submit">Continue restore now</button></form><?php } ?>
                    <?php if (! is_array($job) || in_array($job['phase'], ['decrypt', 'staging', 'set_stage'], true)) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_restore_job_action"><input type="hidden" name="restore_job_action" value="cancel"><?php wp_nonce_field('mozzy_assistance_restore_job_action'); ?><button class="button button-secondary" type="submit">Cancel restore</button></form><?php } ?>
                </div>
            <?php } ?>
        </div>
        <div class="mozzy-guided-restore-footer"><button type="button" class="button button-primary" data-guided-restore-acknowledge>Got it</button></div>
        </dialog>
        <?php

    if ($active) {
        return;
    }
    foreach ((array) $history as $item) {
        $filename = isset($item['filename']) ? sanitize_file_name($item['filename']) : '';
        if ($filename === '' || empty($item['sha256']) || mozzy_assistance_restore_archive_path($filename) === false) {
            continue;
        }
        $dialog_id = 'mozzy-restore-'.substr(sha1($filename), 0, 12);
        ?>
        <dialog class="mozzy-assistance-restore-dialog" id="<?php echo esc_attr($dialog_id); ?>">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="mozzy_assistance_restore_start"><input type="hidden" name="backup_file" value="<?php echo esc_attr($filename); ?>"><?php wp_nonce_field('mozzy_assistance_restore_start'); ?>
                <h2>Restore this verified backup?</h2>
                <p><strong><?php echo esc_html($filename); ?></strong></p>
                <p>Geckada will first create a fresh safety backup. It then overlays site files and restores the database in background batches. <code>wp-config.php</code> and the active Geckada plugin are preserved.</p>
                <label class="mozzy-assistance-field"><span>Type RESTORE to confirm</span><input name="restore_confirmation" pattern="RESTORE" autocomplete="off" required></label>
                <div class="mozzy-assistance-backup-actions"><button class="button" type="button" data-close-dialog>Cancel</button><button class="button button-primary" type="submit">Create safety backup and restore</button></div>
            </form>
        </dialog>
        <?php
    }
}
