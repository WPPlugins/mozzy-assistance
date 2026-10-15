<?php
/**
 * Provider-neutral, resumable recovery of remote Geckada backup archives.
 */
defined('ABSPATH') || exit;

// Native streams and an atomic move are required for resumable remote recovery.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.rename_rename
// Exception messages are internal verification failures and are escaped when rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

function mozzy_assistance_recovery_job()
{
    $job = get_option('mozzy_assistance_recovery_job', null);

    return is_array($job) && ! empty($job['id']) ? $job : null;
}

function mozzy_assistance_recovery_job_save($job)
{
    $job['updated_at'] = time();
    update_option('mozzy_assistance_recovery_job', $job, false);
}

function mozzy_assistance_recovery_status($state, $message, $extra = [])
{
    update_option('mozzy_assistance_recovery_status', array_merge([
        'state' => sanitize_key($state),
        'message' => sanitize_text_field($message),
        'updated_at' => time(),
    ], $extra), false);
}

function mozzy_assistance_recovery_schedule($delay = 5)
{
    if (! wp_next_scheduled('mozzy_assistance_recovery_process')) {
        wp_schedule_single_event(time() + max(1, (int) $delay), 'mozzy_assistance_recovery_process');
    }
}

function mozzy_assistance_recovery_progress($job)
{
    if (($job['phase'] ?? '') === 'set_parts') { return 5 + (int) (90 * ($job['set_index'] ?? 0) / max(1, count($job['set_manifest']['parts'] ?? []))); }
    if (($job['phase'] ?? '') === 'verify') {
        return 95;
    }
    $total = max(1, (int) ($job['bytes_total'] ?? 0));

    return min(90, (int) floor(((int) ($job['bytes_downloaded'] ?? 0) / $total) * 90));
}

function mozzy_assistance_recovery_safe_file_id($id)
{
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{10,200}$/', $id) ? $id : false;
}

function mozzy_assistance_recovery_local_filename($filename, $job_id = '')
{
    $filename = sanitize_file_name($filename);
    if (! mozzy_assistance_set_safe_name($filename)) {
        $filename = 'geckada-recovered-'.sanitize_key($job_id).'.zip';
    }

    return $filename;
}

function mozzy_assistance_backup_google_list()
{
    $settings = mozzy_assistance_backup_settings();
    if ($settings['google_folder_id'] === '') {
        return [];
    }
    $token = mozzy_assistance_backup_access_token();
    if (is_wp_error($token)) {
        return $token;
    }
    $files = mozzy_assistance_set_google_files($token, $settings['google_folder_id']);
    if (is_wp_error($files)) { return $files; }

    $site_hash = hash('sha256', strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST)));
    $site_prefix = 'mozzy-'.sanitize_title((string) wp_parse_url(home_url('/'), PHP_URL_HOST)).'-';
    $backups = [];
    foreach ($files as $file) {
        $name = sanitize_file_name($file['name'] ?? '');
        if (mozzy_assistance_set_is_part($name)) { continue; }
        $properties = isset($file['appProperties']) && is_array($file['appProperties']) ? $file['appProperties'] : [];
        if (! mozzy_assistance_recovery_safe_file_id($file['id'] ?? '') || ! mozzy_assistance_set_safe_name($name)) {
            continue;
        }
        if (! empty($properties['mozzySiteHash']) && ! hash_equals($site_hash, (string) $properties['mozzySiteHash'])) {
            continue;
        }
        if (empty($properties['mozzySiteHash']) && strpos($name, $site_prefix) !== 0) {
            continue;
        }
        $backups[] = [
            'id' => $file['id'],
            'name' => $name,
            'bytes' => max(0, (int) ($file['size'] ?? 0)),
            'created_at' => ! empty($file['createdTime']) ? strtotime($file['createdTime']) : 0,
            'sha256' => preg_match('/^[a-f0-9]{64}$/i', $properties['mozzySha256'] ?? '') ? strtolower($properties['mozzySha256']) : '',
            'md5' => preg_match('/^[a-f0-9]{32}$/i', $file['md5Checksum'] ?? '') ? strtolower($file['md5Checksum']) : '',
            'encrypted' => ($properties['mozzyEncrypted'] ?? '') === '1' || substr($name, -4) === '.mzb',
            'key_id' => preg_match('/^[a-f0-9]{24}$/i', $properties['mozzyKeyId'] ?? '') ? strtolower($properties['mozzyKeyId']) : '',
        ];
    }

    return $backups;
}

function mozzy_assistance_backup_google_download($remote, $target_path, $offset)
{
    $file_id = mozzy_assistance_recovery_safe_file_id($remote['id'] ?? '');
    if ($file_id === false) {
        return new WP_Error('mozzy_recovery_google_id', 'The selected Google Drive backup identifier is invalid.');
    }
    $token = mozzy_assistance_backup_access_token();
    if (is_wp_error($token)) {
        return $token;
    }
    $directory = realpath(mozzy_assistance_backup_directory());
    if ($directory === false || dirname($target_path) !== $directory) {
        return new WP_Error('mozzy_recovery_path', 'The remote recovery path is outside protected backup storage.');
    }
    $chunk_path = $directory.'/.recovery-chunk-'.sanitize_key(basename($target_path)).'.tmp';
    if (is_link($target_path) || is_link($chunk_path)) {
        return new WP_Error('mozzy_recovery_link', 'Remote recovery refused a symbolic-link checkpoint path.');
    }
    $chunk_size = max(1024 * 1024, (int) apply_filters('mozzy_assistance_recovery_chunk_size', 8 * 1024 * 1024));
    $end = $offset + $chunk_size - 1;
    $response = mozzy_assistance_backup_google_request(
        'GET',
        add_query_arg('alt', 'media', 'https://www.googleapis.com/drive/v3/files/'.rawurlencode($file_id)),
        $token,
        [
            'timeout' => 120,
            'headers' => ['Range' => 'bytes='.$offset.'-'.$end],
            'stream' => true,
            'filename' => $chunk_path,
        ]
    );
    $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
    if (! in_array($code, [200, 206], true) || ! is_file($chunk_path)) {
        if (is_file($chunk_path)) {
            wp_delete_file($chunk_path);
        }

        return new WP_Error('mozzy_recovery_google_download', 'Google Drive could not download the next recovery chunk'.($code ? ' (HTTP '.$code.')' : '').'.');
    }
    $content_range = (string) wp_remote_retrieve_header($response, 'content-range');
    if ($code === 206 && (! preg_match('/bytes\s+(\d+)-(\d+)\/(\d+|\*)/i', $content_range, $matches) || (int) $matches[1] !== (int) $offset)) {
        wp_delete_file($chunk_path);

        return new WP_Error('mozzy_recovery_google_range', 'Google Drive returned an unexpected recovery byte range.');
    }
    if ($code === 200 && (int) $offset !== 0) {
        wp_delete_file($chunk_path);

        return new WP_Error('mozzy_recovery_google_resume', 'Google Drive did not honor the requested recovery resume offset.');
    }
    $chunk_bytes = filesize($chunk_path);
    $source = fopen($chunk_path, 'rb');
    $target = fopen($target_path, 'c+b');
    if (! is_resource($source) || ! is_resource($target) || ! ftruncate($target, (int) $offset) || fseek($target, (int) $offset) !== 0) {
        is_resource($source) && fclose($source);
        is_resource($target) && fclose($target);
        wp_delete_file($chunk_path);

        return new WP_Error('mozzy_recovery_write', 'The downloaded recovery chunk could not be checkpointed safely.');
    }
    $written = stream_copy_to_stream($source, $target);
    fflush($target);
    fclose($source);
    fclose($target);
    wp_delete_file($chunk_path);
    if ($written !== $chunk_bytes) {
        return new WP_Error('mozzy_recovery_write', 'The downloaded recovery chunk was not written completely.');
    }

    $new_offset = (int) $offset + (int) $chunk_bytes;
    $total = (int) ($remote['bytes'] ?? 0);
    if ($code === 206 && isset($matches[3]) && $matches[3] !== '*') {
        $total = (int) $matches[3];
    } elseif ($code === 200) {
        $total = $new_offset;
    }

    return [
        'offset' => $new_offset,
        'total' => $total,
        'complete' => $total > 0 && $new_offset >= $total,
    ];
}

function mozzy_assistance_recovery_catalog_refresh()
{
    $catalog = [];
    $errors = [];
    foreach ((array) mozzy_assistance_backup_providers() as $key => $provider) {
        if (empty($provider['connected']) || empty($provider['list_callback']) || ! is_callable($provider['list_callback'])) {
            continue;
        }
        $label = sanitize_text_field($provider['label'] ?? $key);
        $items = call_user_func($provider['list_callback']);
        if (is_wp_error($items)) {
            $errors[$key] = $items->get_error_message();
            continue;
        }
        foreach ((array) $items as $item) {
            if (! is_array($item) || empty($item['id']) || empty($item['name'])) {
                continue;
            }
            $catalog[] = [
                'provider' => sanitize_key($key),
                'provider_label' => $label,
                'id' => sanitize_text_field($item['id']),
                'name' => sanitize_file_name($item['name']),
                'bytes' => max(0, (int) ($item['bytes'] ?? 0)),
                'created_at' => max(0, (int) ($item['created_at'] ?? 0)),
                'sha256' => preg_match('/^[a-f0-9]{64}$/i', $item['sha256'] ?? '') ? strtolower($item['sha256']) : '',
                'md5' => preg_match('/^[a-f0-9]{32}$/i', $item['md5'] ?? '') ? strtolower($item['md5']) : '',
                'encrypted' => ! empty($item['encrypted']) || substr(sanitize_file_name($item['name']), -4) === '.mzb',
                'key_id' => preg_match('/^[a-f0-9]{24}$/i', $item['key_id'] ?? '') ? strtolower($item['key_id']) : '',
            ];
        }
    }
    usort($catalog, function ($first, $second) {
        return $second['created_at'] - $first['created_at'];
    });
    update_option('mozzy_assistance_remote_backup_catalog', [
        'items' => array_slice($catalog, 0, 100),
        'errors' => array_map('sanitize_text_field', $errors),
        'refreshed_at' => time(),
    ], false);

    return ['items' => $catalog, 'errors' => $errors];
}

function mozzy_assistance_recovery_catalog_item($provider_key, $remote_id)
{
    $catalog = (array) get_option('mozzy_assistance_remote_backup_catalog', []);
    foreach ((array) ($catalog['items'] ?? []) as $item) {
        if (is_array($item) && ($item['provider'] ?? '') === $provider_key && hash_equals((string) ($item['id'] ?? ''), (string) $remote_id)) {
            return $item;
        }
    }

    return null;
}

function mozzy_assistance_recovery_cleanup($job, $remove_completed = false)
{
    foreach (array_merge(glob(mozzy_assistance_backup_directory().'/.set-recovery-'.$job['id'].'-*.tmp') ?: [], [mozzy_assistance_backup_directory().'/.recovery-manifest-'.$job['id'].'.zip']) as $temp) { if (is_file($temp)) { wp_delete_file($temp); } }
    $directory = realpath(mozzy_assistance_backup_directory());
    if ($directory === false) {
        return;
    }
    foreach (['part_path', 'chunk_path'] as $key) {
        $path = ! empty($job[$key]) ? realpath($job[$key]) : false;
        if ($path !== false && dirname($path) === $directory && is_file($path)) {
            wp_delete_file($path);
        }
    }
    if ($remove_completed && ! empty($job['final_path'])) {
        $path = realpath($job['final_path']);
        if ($path !== false && dirname($path) === $directory && is_file($path)) {
            wp_delete_file($path);
        }
    }
}

function mozzy_assistance_recovery_end($job, $state, $message, $remove_partial = true)
{
    if ($remove_partial) {
        mozzy_assistance_recovery_cleanup($job);
    }
    delete_option('mozzy_assistance_recovery_job');
    wp_clear_scheduled_hook('mozzy_assistance_recovery_process');
    mozzy_assistance_recovery_status($state, $message, [
        'progress' => $state === 'success' ? 100 : mozzy_assistance_recovery_progress($job),
        'filename' => sanitize_file_name($job['filename'] ?? ''),
    ]);
    if ($state === 'error' && function_exists('mozzy_assistance_send')) {
        mozzy_assistance_send([
            'event' => 'application_error',
            'title' => 'Remote WordPress backup recovery failed',
            'message' => sanitize_text_field($message),
            'severity' => 'high',
            'fingerprint' => 'wordpress-remote-recovery-'.sha1((string) ($job['provider'] ?? '').'|'.(string) ($job['remote_id'] ?? '').'|'.$message),
        ]);
    }
}

function mozzy_assistance_recovery_verify(&$job)
{
    if (! is_file($job['part_path']) || filesize($job['part_path']) !== (int) $job['bytes_total']) {
        throw new RuntimeException('The recovered backup size does not match the remote archive.');
    }
    if (! empty($job['md5'])) {
        $md5 = hash_file('md5', $job['part_path']);
        if (! is_string($md5) || ! hash_equals($job['md5'], $md5)) {
            throw new RuntimeException('The recovered backup failed its remote MD5 transport check.');
        }
    }
    $sha256 = hash_file('sha256', $job['part_path']);
    if (! is_string($sha256) || (! empty($job['sha256']) && ! hash_equals($job['sha256'], $sha256))) {
        throw new RuntimeException('The recovered backup failed its SHA-256 integrity check.');
    }

    $directory = realpath(mozzy_assistance_backup_directory());
    $filename = mozzy_assistance_recovery_local_filename($job['filename'], $job['id']);
    $final_path = $directory.'/'.$filename;
    $created_final = false;
    if (file_exists($final_path)) {
        if (hash_file('sha256', $final_path) === $sha256) {
            wp_delete_file($job['part_path']);
        } else {
            $filename = preg_replace('/\.(zip|mzb)$/i', '-remote-'.sanitize_key($job['id']).'.$1', $filename);
            $final_path = $directory.'/'.$filename;
            if (file_exists($final_path)) {
                throw new RuntimeException('A different local recovery archive already uses the safe destination filename.');
            }
        }
    }
    if (! file_exists($final_path)) {
        if (! rename($job['part_path'], $final_path)) {
            throw new RuntimeException('The verified remote backup could not be moved into protected local storage.');
        }
        $created_final = true;
    }
    @chmod($final_path, 0600);
    $job['filename'] = $filename;
    $job['final_path'] = $final_path;
    $validation = mozzy_assistance_restore_validate_archive($filename, $sha256);
    if (is_wp_error($validation)) {
        if ($created_final && is_file($final_path)) {
            wp_delete_file($final_path);
        }
        throw new RuntimeException($validation->get_error_message());
    }

    if (! empty($validation['encrypted']) || ($validation['manifest']['format'] ?? '') === 'mozzy-backup-set') {
        $job['phase'] = 'set_parts'; $job['set_validation'] = $validation; $job['set_sha256'] = $sha256;
        mozzy_assistance_recovery_job_save($job); mozzy_assistance_recovery_schedule(1); return;
    }
    mozzy_assistance_recovery_publish_verified($job, $validation, $sha256);
}

function mozzy_assistance_recovery_publish_verified($job, $validation, $sha256)
{
    $filename = $job['filename']; $final_path = $job['final_path'];
    $history = (array) get_option('mozzy_assistance_backup_history', []);
    $history = array_values(array_filter($history, function ($item) use ($filename) {
        return ! is_array($item) || ($item['filename'] ?? '') !== $filename;
    }));
    array_unshift($history, [
        'filename' => $filename,
        'bytes' => filesize($final_path) + array_sum(array_column($job['set_manifest']['parts'] ?? [], 'bytes')),
        'parts' => $job['set_manifest']['parts'] ?? [],
        'sha256' => $sha256,
        'created_at' => time(),
        'drive_id' => $job['provider'] === 'google_drive' ? $job['remote_id'] : '',
        'drive_error' => '',
        'destinations' => [$job['provider'] => $job['remote_id']],
        'destination_errors' => [],
        'purpose' => 'remote_recovery',
        'remote_created_at' => (int) ($job['remote_created_at'] ?? 0),
        'encrypted' => ! empty($validation['encrypted']),
        'encryption_key_id' => ! empty($validation['encrypted']) ? sanitize_key($validation['encryption']['header']['key_id'] ?? '') : '',
        'plaintext_sha256' => ! empty($validation['encrypted']) ? sanitize_text_field($validation['encryption']['header']['plaintext_sha256'] ?? '') : '',
    ]);
    update_option('mozzy_assistance_backup_history', array_slice($history, 0, 20), false);
    mozzy_assistance_backup_cleanup([]);
    mozzy_assistance_recovery_end($job, 'success', 'Remote backup downloaded and verified. Use Restore beside the recovered local copy when ready.', false);
}

function mozzy_assistance_recovery_process()
{
    $job = mozzy_assistance_recovery_job();
    if (! $job) {
        return;
    }
    $lock = get_option('mozzy_assistance_recovery_process_lock', null);
    if (is_array($lock) && (int) ($lock['expires'] ?? 0) > time()) {
        return;
    }
    if ($lock !== null) {
        delete_option('mozzy_assistance_recovery_process_lock');
    }
    if (! add_option('mozzy_assistance_recovery_process_lock', ['job_id' => $job['id'], 'expires' => time() + 5 * MINUTE_IN_SECONDS], '', 'no')) {
        return;
    }
    register_shutdown_function(function () use ($job) {
        $current = get_option('mozzy_assistance_recovery_process_lock', null);
        if (is_array($current) && ($current['job_id'] ?? '') === ($job['id'] ?? '')) {
            delete_option('mozzy_assistance_recovery_process_lock');
        }
    });
    if (! empty($job['cancel_requested'])) {
        mozzy_assistance_recovery_end($job, 'cancelled', 'Remote recovery cancelled. Partial download files were removed.');

        return;
    }
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        // A remote request may require the configured network timeout for one chunk.
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        @set_time_limit(120);
    }
    try {
        if (($job['phase'] ?? '') === 'set_parts') {
            mozzy_assistance_set_recovery_step($job);
            if (mozzy_assistance_recovery_job()) { mozzy_assistance_recovery_job_save($job); mozzy_assistance_recovery_status('running', 'Downloading and verifying all parts of the backup set…', ['progress' => mozzy_assistance_recovery_progress($job), 'filename' => $job['filename']]); mozzy_assistance_recovery_schedule(1); }
            return;
        }
        if (($job['phase'] ?? '') === 'download') {
            $providers = (array) mozzy_assistance_backup_providers();
            $provider = $providers[$job['provider']] ?? null;
            if (! is_array($provider) || empty($provider['connected']) || empty($provider['download_callback']) || ! is_callable($provider['download_callback'])) {
                throw new RuntimeException('The selected remote backup provider is unavailable.');
            }
            $result = call_user_func($provider['download_callback'], [
                'id' => $job['remote_id'],
                'name' => $job['filename'],
                'bytes' => $job['bytes_total'],
            ], $job['part_path'], (int) $job['bytes_downloaded']);
            if (is_wp_error($result)) {
                throw new RuntimeException($result->get_error_message());
            }
            $job['bytes_downloaded'] = (int) ($result['offset'] ?? 0);
            $job['bytes_total'] = max((int) $job['bytes_total'], (int) ($result['total'] ?? 0));
            $job['phase'] = ! empty($result['complete']) ? 'verify' : 'download';
            $job['attempts'] = 0;
            mozzy_assistance_recovery_job_save($job);
            mozzy_assistance_recovery_status('running', $job['phase'] === 'verify' ? 'Remote download complete. Verifying checksums and archive identity…' : 'Downloading remote backup in resumable chunks…', [
                'progress' => mozzy_assistance_recovery_progress($job),
                'filename' => $job['filename'],
            ]);
            mozzy_assistance_recovery_schedule(1);

            return;
        }
        if (($job['phase'] ?? '') === 'verify') {
            mozzy_assistance_recovery_verify($job);

            return;
        }
        throw new RuntimeException('Remote recovery entered an unknown stage.');
    } catch (Exception $exception) {
        $job['attempts'] = ((int) ($job['attempts'] ?? 0)) + 1;
        $job['last_error'] = sanitize_text_field($exception->getMessage());
        if (($job['phase'] ?? '') === 'verify' || $job['attempts'] >= 3) {
            $prefix = ($job['phase'] ?? '') === 'verify'
                ? 'Remote recovery verification failed: '
                : 'Remote recovery stopped after three failed attempts: ';
            mozzy_assistance_recovery_end($job, 'error', $prefix.$exception->getMessage());

            return;
        }
        mozzy_assistance_recovery_job_save($job);
        mozzy_assistance_recovery_status('retrying', 'Remote recovery will retry automatically: '.$exception->getMessage(), [
            'progress' => mozzy_assistance_recovery_progress($job),
            'filename' => $job['filename'],
            'attempt' => $job['attempts'],
        ]);
        mozzy_assistance_recovery_schedule(60);
    }
}

function mozzy_assistance_recovery_recover_stalled_job()
{
    $job = mozzy_assistance_recovery_job();
    if ($job && (int) ($job['updated_at'] ?? 0) < time() - 180 && ! wp_next_scheduled('mozzy_assistance_recovery_process')) {
        mozzy_assistance_recovery_schedule(1);
    }
}

add_action('mozzy_assistance_recovery_process', 'mozzy_assistance_recovery_process');
add_action('init', 'mozzy_assistance_recovery_recover_stalled_job');

add_action('admin_post_mozzy_assistance_remote_backups_refresh', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to view remote backups.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_remote_backups_refresh');
    $result = mozzy_assistance_recovery_catalog_refresh();
    mozzy_assistance_set_notice(
        $result['errors'] === [] ? 'success' : 'error',
        $result['errors'] === [] ? 'Remote backup catalogue refreshed.' : 'Some remote backups could not be listed: '.implode(' ', $result['errors'])
    );
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_recovery_start', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to recover remote backups.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_recovery_start');
    if (mozzy_assistance_recovery_job() || mozzy_assistance_backup_job() || mozzy_assistance_restore_job() || (function_exists('mozzy_assistance_protected_update_job') && mozzy_assistance_protected_update_job())) {
        mozzy_assistance_set_notice('error', 'Wait for the current backup, recovery, restore, or protected update to finish.');
        mozzy_assistance_backup_redirect();
    }
    $provider_key = isset($_POST['provider']) ? sanitize_key(wp_unslash($_POST['provider'])) : '';
    $remote_id = isset($_POST['remote_id']) ? sanitize_text_field(wp_unslash($_POST['remote_id'])) : '';
    $remote = mozzy_assistance_recovery_catalog_item($provider_key, $remote_id);
    $providers = (array) mozzy_assistance_backup_providers();
    $provider = $providers[$provider_key] ?? null;
    if (! is_array($remote) || ! is_array($provider) || empty($provider['connected']) || empty($provider['download_callback']) || ! is_callable($provider['download_callback'])) {
        mozzy_assistance_set_notice('error', 'Refresh remote backups and select an available recovery archive.');
        mozzy_assistance_backup_redirect();
    }
    if (! empty($remote['encrypted']) && ! empty($remote['key_id']) && is_wp_error(mozzy_assistance_encryption_key($remote['key_id']))) {
        mozzy_assistance_set_notice('error', 'Import recovery key '.substr($remote['key_id'], 0, 8).' before downloading this encrypted backup.');
        mozzy_assistance_backup_redirect();
    }
    $directory = mozzy_assistance_backup_prepare_directory();
    if (is_wp_error($directory)) {
        mozzy_assistance_set_notice('error', $directory->get_error_message());
        mozzy_assistance_backup_redirect();
    }
    $required_bytes = max(1, (int) $remote['bytes']);
    $available_bytes = @disk_free_space($directory);
    if (is_numeric($available_bytes) && $available_bytes < $required_bytes + 20 * 1024 * 1024) {
        mozzy_assistance_set_notice('error', 'Protected backup storage does not have enough free space to recover this remote archive safely.');
        mozzy_assistance_backup_redirect();
    }
    $id = wp_generate_password(20, false, false);
    $job = [
        'id' => $id,
        'phase' => 'download',
        'started_at' => time(),
        'updated_at' => time(),
        'attempts' => 0,
        'cancel_requested' => false,
        'provider' => $provider_key,
        'provider_label' => sanitize_text_field($provider['label'] ?? $provider_key),
        'remote_id' => $remote_id,
        'filename' => mozzy_assistance_recovery_local_filename($remote['name'], $id),
        'bytes_total' => $required_bytes,
        'bytes_downloaded' => 0,
        'sha256' => $remote['sha256'],
        'md5' => $remote['md5'],
        'remote_created_at' => (int) $remote['created_at'],
        'encryption_key_id' => sanitize_key($remote['key_id'] ?? ''),
        'part_path' => $directory.'/.recovery-'.$id.'.part',
        'chunk_path' => $directory.'/.recovery-chunk-'.sanitize_key('.recovery-'.$id.'.part').'.tmp',
    ];
    mozzy_assistance_recovery_job_save($job);
    mozzy_assistance_recovery_status('running', 'Starting resumable download from '.$job['provider_label'].'…', [
        'progress' => 0,
        'filename' => $job['filename'],
    ]);
    mozzy_assistance_recovery_schedule(1);
    mozzy_assistance_set_notice('success', 'Remote recovery started. The archive will be verified before it becomes available to restore.');
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_recovery_action', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage remote recovery.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_recovery_action');
    $job = mozzy_assistance_recovery_job();
    $action = isset($_POST['recovery_action']) ? sanitize_key(wp_unslash($_POST['recovery_action'])) : '';
    if (! $job) {
        mozzy_assistance_set_notice('error', 'No remote recovery job is active.');
    } elseif ($action === 'cancel') {
        $job['cancel_requested'] = true;
        mozzy_assistance_recovery_job_save($job);
        wp_clear_scheduled_hook('mozzy_assistance_recovery_process');
        mozzy_assistance_recovery_process();
        mozzy_assistance_set_notice('success', 'Remote recovery cancelled and partial files removed.');
    } elseif ($action === 'continue') {
        wp_clear_scheduled_hook('mozzy_assistance_recovery_process');
        mozzy_assistance_recovery_process();
        mozzy_assistance_set_notice('success', 'Remote recovery completed another batch and will continue automatically.');
    }
    mozzy_assistance_backup_redirect();
});

function mozzy_assistance_recovery_render()
{
    if (!mozzy_assistance_access_allowed('owner')) return;
    $job = mozzy_assistance_recovery_job();
    $status = (array) get_option('mozzy_assistance_recovery_status', []);
    $catalog = (array) get_option('mozzy_assistance_remote_backup_catalog', []);
    $providers = (array) mozzy_assistance_backup_providers();
    $recoverable_providers = array_filter($providers, function ($provider) {
        return ! empty($provider['connected']) && ! empty($provider['list_callback']) && is_callable($provider['list_callback']) && ! empty($provider['download_callback']) && is_callable($provider['download_callback']);
    });
    ?>
    <div class="mozzy-assistance-remote-backups"<?php echo $job ? ' data-mozzy-auto-refresh' : ''; ?>>
        <h3>Remote recovery</h3>
        <p>Recover a remote archive into protected local storage. Geckada verifies transport checksums, SHA-256 when available, ZIP integrity, and website identity before enabling Restore.</p>
        <?php if ($job || ! empty($status['message'])) {
            $progress = $job ? mozzy_assistance_recovery_progress($job) : (int) ($status['progress'] ?? 0); ?>
            <div class="mozzy-assistance-backup-status"><strong>Remote recovery</strong><br><?php echo esc_html($status['message'] ?? 'Preparing remote recovery…'); ?><?php if ($job) { ?><progress max="100" value="<?php echo esc_attr($progress); ?>" aria-label="Remote recovery progress: <?php echo esc_attr($progress); ?> percent"></progress><small><?php echo esc_html($progress); ?>% · <?php echo esc_html(ucfirst($job['phase'])); ?></small><?php } ?></div>
        <?php } ?>
        <div class="mozzy-assistance-backup-actions">
            <?php if ($recoverable_providers !== []) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_remote_backups_refresh"><?php wp_nonce_field('mozzy_assistance_remote_backups_refresh'); ?><button class="button button-secondary" type="submit" <?php disabled((bool) $job); ?>>Refresh remote backups</button></form><?php } ?>
            <?php if ($job) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_recovery_action"><input type="hidden" name="recovery_action" value="continue"><?php wp_nonce_field('mozzy_assistance_recovery_action'); ?><button class="button button-secondary" type="submit">Continue now</button></form><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_recovery_action"><input type="hidden" name="recovery_action" value="cancel"><?php wp_nonce_field('mozzy_assistance_recovery_action'); ?><button class="button button-secondary" type="submit">Cancel recovery</button></form><?php } ?>
        </div>
        <?php if (! $job && ! empty($catalog['items'])) { ?>
            <table class="widefat striped"><thead><tr><th>Remote backup</th><th>Size</th><th>Provider</th><th>Integrity</th><th></th></tr></thead><tbody>
            <?php foreach (array_slice((array) $catalog['items'], 0, 20) as $remote) {
                $key_available = empty($remote['key_id']) || ! is_wp_error(mozzy_assistance_encryption_key($remote['key_id'])); ?><tr><td><strong><?php echo esc_html($remote['name']); ?></strong><br><small><?php echo ! empty($remote['created_at']) ? esc_html(wp_date('j M Y, g:i a', $remote['created_at'])) : 'Date unavailable'; ?></small></td><td><?php echo esc_html(size_format((int) $remote['bytes'], 1)); ?></td><td><?php echo esc_html($remote['provider_label']); ?></td><td><?php echo ! empty($remote['sha256']) ? 'SHA-256 metadata' : (! empty($remote['md5']) ? 'MD5 + calculate SHA-256' : 'Verify after download'); ?><?php echo ! empty($remote['encrypted']) ? ($key_available ? ' · Key ready' : ' · Import key '.esc_html(substr($remote['key_id'], 0, 8))) : ''; ?></td><td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_recovery_start"><input type="hidden" name="provider" value="<?php echo esc_attr($remote['provider']); ?>"><input type="hidden" name="remote_id" value="<?php echo esc_attr($remote['id']); ?>"><?php wp_nonce_field('mozzy_assistance_recovery_start'); ?><button class="button button-small" type="submit" <?php disabled(! $key_available); ?>>Recover locally</button></form></td></tr><?php } ?>
            </tbody></table>
        <?php } elseif (! $job && $recoverable_providers === []) { ?><p><small>Connect a recovery-capable remote storage provider to browse remote backups.</small></p><?php } elseif (! $job) { ?><p><small>Refresh the remote catalogue to browse available backups.</small></p><?php } ?>
    </div>
    <?php
}
