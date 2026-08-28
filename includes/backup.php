<?php
/**
 * Local and Google Drive backups for Mozzy Assistance.
 *
 * This file intentionally uses only WordPress and PHP APIs so the connector does
 * not ship an SDK that can collide with another plugin's Composer dependencies.
 */
defined('ABSPATH') || exit;

// Native streams keep large remote uploads and downloads out of PHP memory.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_readfile,WordPress.WP.AlternativeFunctions.file_system_operations_chmod

function mozzy_assistance_backup_settings()
{
    return wp_parse_args((array) get_option('mozzy_assistance_backup_settings', []), [
        'enabled' => 'no',
        'schedule' => 'weekly',
        'retention' => 4,
        'database' => 'yes',
        'files' => 'yes',
        'backup_preset' => 'full',
        'uploads' => 'yes',
        'plugins' => 'yes',
        'plugin_scope' => 'all',
        'themes' => 'yes',
        'theme_scope' => 'all',
        'wordpress_core' => 'yes',
        'other_content' => 'yes',
        'encryption' => 'no',
        'google_client_id' => '',
        'google_client_secret' => '',
        'google_refresh_token' => '',
        'google_access_token' => '',
        'google_token_expires' => 0,
        'google_folder_name' => 'Mozzy Backups',
        'google_folder_id' => '',
        'b2_endpoint' => '',
        'b2_region' => '',
        'b2_bucket' => '',
        'b2_path' => 'Mozzy Backups',
        'b2_access_key' => '',
        'b2_secret_key' => '',
        's3_endpoint' => '',
        's3_region' => 'us-east-1',
        's3_bucket' => '',
        's3_path' => 'Mozzy Backups',
        's3_access_key' => '',
        's3_secret_key' => '',
    ]);
}

function mozzy_assistance_backup_scope_for_preset($preset)
{
    if ($preset === 'essential') {
        return [
            'database' => 'yes',
            'uploads' => 'yes',
            'plugins' => 'yes',
            'plugin_scope' => 'active',
            'themes' => 'yes',
            'theme_scope' => 'active',
            'wordpress_core' => 'no',
            'other_content' => 'yes',
        ];
    }

    return [
        'database' => 'yes',
        'uploads' => 'yes',
        'plugins' => 'yes',
        'plugin_scope' => 'all',
        'themes' => 'yes',
        'theme_scope' => 'all',
        'wordpress_core' => 'yes',
        'other_content' => 'yes',
    ];
}

function mozzy_assistance_backup_normalize_scope($values)
{
    $preset = in_array($values['backup_preset'] ?? '', ['full', 'essential', 'custom'], true) ? $values['backup_preset'] : 'full';
    if ($preset !== 'custom') {
        return array_merge(['backup_preset' => $preset], mozzy_assistance_backup_scope_for_preset($preset), ['files' => 'yes']);
    }
    $scope = [
        'backup_preset' => 'custom',
        'database' => ($values['database'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'uploads' => ($values['uploads'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'plugins' => ($values['plugins'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'plugin_scope' => ($values['plugin_scope'] ?? '') === 'active' ? 'active' : 'all',
        'themes' => ($values['themes'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'theme_scope' => ($values['theme_scope'] ?? '') === 'active' ? 'active' : 'all',
        'wordpress_core' => ($values['wordpress_core'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'other_content' => ($values['other_content'] ?? 'no') === 'yes' ? 'yes' : 'no',
    ];
    $scope['files'] = in_array('yes', [$scope['uploads'], $scope['plugins'], $scope['themes'], $scope['wordpress_core'], $scope['other_content']], true) ? 'yes' : 'no';

    return $scope;
}

function mozzy_assistance_backup_update_settings($values)
{
    $settings = array_merge(mozzy_assistance_backup_settings(), $values);

    if (get_option('mozzy_assistance_backup_settings', null) === null) {
        add_option('mozzy_assistance_backup_settings', $settings, '', 'no');
    } else {
        update_option('mozzy_assistance_backup_settings', $settings, false);
    }
}

function mozzy_assistance_backup_managed_policy()
{
    $policy = get_option('mozzy_assistance_backup_managed_policy', null);

    return is_array($policy) && ! empty($policy['revision']) ? $policy : null;
}

function mozzy_assistance_backup_apply_control_response($response)
{
    if (is_wp_error($response) || ! function_exists('wp_remote_retrieve_body')) {
        return;
    }

    $payload = json_decode(wp_remote_retrieve_body($response), true);
    $control = is_array($payload) && isset($payload['backup_control']) && is_array($payload['backup_control'])
        ? $payload['backup_control']
        : null;
    if (! is_array($control)) {
        return;
    }

    if (empty($control['managed']) || ! is_array($control['policy'])) {
        delete_option('mozzy_assistance_backup_managed_policy');
        wp_clear_scheduled_hook('mozzy_assistance_managed_backup');
        mozzy_assistance_backup_schedule();

        return;
    }

    $policy = $control['policy'];
    if (! in_array($policy['frequency'] ?? '', ['daily', 'weekly', 'monthly', 'quarterly'], true)
        || ! in_array($policy['preset'] ?? '', ['full', 'essential'], true)
        || empty($policy['revision'])) {
        return;
    }

    update_option('mozzy_assistance_backup_managed_policy', $policy, false);
    mozzy_assistance_backup_update_settings(array_merge([
        'enabled' => ! empty($policy['enabled']) ? 'yes' : 'no',
        'retention' => max(1, min(30, (int) ($policy['retention'] ?? 4))),
    ], mozzy_assistance_backup_normalize_scope(['backup_preset' => $policy['preset']])));
    mozzy_assistance_backup_schedule();

    $command = isset($control['command']) && is_array($control['command']) ? $control['command'] : null;
    if (! is_array($command) || ($command['type'] ?? '') !== 'backup_now' || empty($command['id'])) {
        return;
    }
    if (get_option('mozzy_assistance_last_backup_command', '') === $command['id']) {
        return;
    }

    update_option('mozzy_assistance_last_backup_command', sanitize_text_field($command['id']), false);
    $result = mozzy_assistance_backup_run([
        'purpose' => 'remote',
        'command_id' => sanitize_text_field($command['id']),
    ]);
    mozzy_assistance_send([
        'event' => 'backup_command_ack',
        'backup' => [
            'command_id' => sanitize_text_field($command['id']),
            'state' => is_wp_error($result) ? 'rejected' : 'accepted',
            'message' => is_wp_error($result) ? $result->get_error_message() : 'Remote backup request accepted by WordPress.',
        ],
    ]);
}

function mozzy_assistance_backup_secret_key()
{
    return hash('sha256', wp_salt('auth'), true);
}

function mozzy_assistance_backup_encrypt($plain_text)
{
    if ($plain_text === '') {
        return '';
    }

    if (! function_exists('openssl_encrypt')) {
        return new WP_Error('mozzy_backup_crypto', 'OpenSSL is required to protect Google Drive credentials.');
    }

    try {
        $iv = random_bytes(12);
    } catch (Exception $exception) {
        return new WP_Error('mozzy_backup_crypto', 'WordPress could not generate secure credential encryption data.');
    }

    $tag = '';
    $ciphertext = openssl_encrypt($plain_text, 'aes-256-gcm', mozzy_assistance_backup_secret_key(), OPENSSL_RAW_DATA, $iv, $tag);

    return $ciphertext === false ? new WP_Error('mozzy_backup_crypto', 'Google Drive credentials could not be encrypted.') : base64_encode($iv.$tag.$ciphertext);
}

function mozzy_assistance_backup_decrypt($encoded)
{
    if (! is_string($encoded) || $encoded === '' || ! function_exists('openssl_decrypt')) {
        return '';
    }

    $payload = base64_decode($encoded, true);
    if ($payload === false || strlen($payload) < 29) {
        return '';
    }

    $plain_text = openssl_decrypt(
        substr($payload, 28),
        'aes-256-gcm',
        mozzy_assistance_backup_secret_key(),
        OPENSSL_RAW_DATA,
        substr($payload, 0, 12),
        substr($payload, 12, 16)
    );

    return is_string($plain_text) ? $plain_text : '';
}

function mozzy_assistance_backup_directory()
{
    $uploads = wp_upload_dir(null, false);
    if (! is_array($uploads) || ! empty($uploads['error']) || empty($uploads['basedir'])) {
        return '';
    }

    return wp_normalize_path(trailingslashit($uploads['basedir']).'mozzy-assistance/backups');
}

function mozzy_assistance_backup_legacy_directory()
{
    // Versions through 3.1.0 stored archives here. This path is read-only compatibility;
    // all new files are written beneath the uploads directory returned by WordPress.
    return wp_normalize_path(WP_CONTENT_DIR.'/mozzy-backups');
}

function mozzy_assistance_backup_storage_directories()
{
    return array_values(array_unique(array_filter([
        mozzy_assistance_backup_directory(),
        mozzy_assistance_backup_legacy_directory(),
    ])));
}

function mozzy_assistance_backup_existing_file($filename)
{
    $filename = sanitize_file_name($filename);
    if ($filename === '') {
        return false;
    }

    foreach (mozzy_assistance_backup_storage_directories() as $storage_directory) {
        $directory = realpath($storage_directory);
        $path = $directory !== false ? realpath($directory.'/'.$filename) : false;
        if ($path !== false && dirname($path) === $directory && is_file($path) && is_readable($path)) {
            return $path;
        }
    }

    return false;
}

function mozzy_assistance_backup_prepare_directory()
{
    $directory = mozzy_assistance_backup_directory();

    if ($directory === '' || ! wp_mkdir_p($directory) || ! wp_is_writable($directory)) {
        return new WP_Error('mozzy_backup_directory', 'The protected backup directory is not writable.');
    }
    @chmod($directory, 0750);

    if (! file_exists($directory.'/index.php')) {
        file_put_contents($directory.'/index.php', "<?php\n// Silence is golden.\n");
    }
    if (! file_exists($directory.'/.htaccess')) {
        file_put_contents($directory.'/.htaccess', "Require all denied\nDeny from all\n");
    }
    if (! file_exists($directory.'/web.config')) {
        file_put_contents($directory.'/web.config', '<configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>');
    }

    return $directory;
}

function mozzy_assistance_backup_schedule()
{
    $settings = mozzy_assistance_backup_settings();
    $scheduled = wp_next_scheduled('mozzy_assistance_backup');
    $managed = mozzy_assistance_backup_managed_policy();

    if ($managed) {
        if ($scheduled) {
            wp_clear_scheduled_hook('mozzy_assistance_backup');
        }
        wp_clear_scheduled_hook('mozzy_assistance_managed_backup');
        if (! empty($managed['enabled']) && ! empty($managed['next_run_at'])) {
            $next = strtotime($managed['next_run_at']);
            if ($next !== false) {
                wp_schedule_single_event(max(time() + 5, $next), 'mozzy_assistance_managed_backup', [$managed['revision']]);
            }
        }

        return;
    }

    if ($settings['enabled'] !== 'yes' || ! in_array($settings['schedule'], ['daily', 'weekly'], true)) {
        if ($scheduled) {
            wp_clear_scheduled_hook('mozzy_assistance_backup');
        }

        return;
    }

    $current_schedule = $scheduled ? wp_get_schedule('mozzy_assistance_backup') : false;
    if ($scheduled && $current_schedule !== $settings['schedule']) {
        wp_clear_scheduled_hook('mozzy_assistance_backup');
        $scheduled = false;
    }

    if (! $scheduled) {
        // Start away from activation requests; WP-Cron runs at the next site visit.
        wp_schedule_event(time() + HOUR_IN_SECONDS, $settings['schedule'], 'mozzy_assistance_backup');
    }
}

function mozzy_assistance_backup_clear_schedule()
{
    wp_clear_scheduled_hook('mozzy_assistance_backup');
    wp_clear_scheduled_hook('mozzy_assistance_managed_backup');
    wp_clear_scheduled_hook('mozzy_assistance_backup_process');
}

register_deactivation_hook(dirname(__DIR__).'/mozzy-assistance.php', 'mozzy_assistance_backup_clear_schedule');
add_action('mozzy_assistance_backup', 'mozzy_assistance_backup_run');
add_action('mozzy_assistance_managed_backup', function ($revision) {
    $policy = mozzy_assistance_backup_managed_policy();
    if (! is_array($policy) || ! hash_equals((string) $policy['revision'], (string) $revision)) {
        return;
    }

    $result = mozzy_assistance_backup_run([
        'purpose' => 'managed_schedule',
        'policy_revision' => sanitize_text_field($revision),
    ]);
    if (is_wp_error($result) && function_exists('mozzy_assistance_send')) {
        mozzy_assistance_send([
            'event' => 'backup_status',
            'backup' => [
                'state' => 'error',
                'purpose' => 'managed_schedule',
                'message' => $result->get_error_message(),
            ],
        ]);
    }
}, 10, 1);

function mozzy_assistance_backup_lock()
{
    $lock = (array) get_option('mozzy_assistance_backup_lock', []);
    if (! empty($lock['expires']) && (int) $lock['expires'] < time()) {
        delete_option('mozzy_assistance_backup_lock');
    }

    return add_option('mozzy_assistance_backup_lock', [
        'started' => time(),
        'expires' => time() + 6 * HOUR_IN_SECONDS,
    ], '', 'no');
}

function mozzy_assistance_backup_status($state, $message, $extra = [])
{
    $status = array_merge([
        'state' => sanitize_key($state),
        'message' => sanitize_text_field($message),
        'updated_at' => time(),
    ], $extra);
    update_option('mozzy_assistance_backup_status', $status, false);

    if (! function_exists('mozzy_assistance_send') || ! mozzy_assistance_is_enabled()) {
        return;
    }
    $job = function_exists('mozzy_assistance_backup_job') ? mozzy_assistance_backup_job() : null;
    $context = is_array($job) ? (array) ($job['context'] ?? []) : (array) ($extra['context'] ?? []);
    $purpose = sanitize_key($extra['purpose'] ?? ($context['purpose'] ?? 'manual'));
    $managed = mozzy_assistance_backup_managed_policy();
    if (! $managed && ! in_array($purpose, ['remote', 'managed_schedule'], true)) {
        return;
    }

    $terminal = in_array($state, ['success', 'warning', 'error', 'cancelled'], true);
    $last_reported = (int) get_option('mozzy_assistance_backup_last_reported_at', 0);
    if (! $terminal && $last_reported > time() - 30) {
        return;
    }
    update_option('mozzy_assistance_backup_last_reported_at', time(), false);

    $destinations = array_values(array_map('sanitize_text_field', (array) ($extra['destinations'] ?? [])));
    mozzy_assistance_send([
        'event' => 'backup_status',
        'backup' => [
            'job_id' => sanitize_text_field($extra['job_id'] ?? ($job['id'] ?? '')),
            'command_id' => sanitize_text_field($extra['command_id'] ?? ($context['command_id'] ?? '')),
            'state' => sanitize_key($state),
            'phase' => sanitize_key($extra['phase'] ?? ($job['phase'] ?? '')),
            'progress' => max(0, min(100, (int) ($extra['progress'] ?? 0))),
            'message' => sanitize_text_field($message),
            'filename' => sanitize_file_name($extra['filename'] ?? ($job['filename'] ?? '')),
            'bytes' => max(0, (int) ($extra['bytes'] ?? 0)),
            'destinations' => $destinations,
            'destination_errors' => array_values(array_map('sanitize_text_field', (array) ($extra['destination_errors'] ?? []))),
            'purpose' => $purpose,
            'started_at' => ! empty($job['started_at']) ? gmdate('c', (int) $job['started_at']) : null,
            'finished_at' => $terminal ? gmdate('c') : null,
        ],
    ]);
}

function mozzy_assistance_backup_sql_value($value)
{
    if ($value === null) {
        return 'NULL';
    }

    // Hex literals preserve null bytes, emoji and arbitrary connection encodings.
    return "X'".bin2hex((string) $value)."'";
}

function mozzy_assistance_backup_path_excluded($path)
{
    $path = wp_normalize_path($path);
    $uploads = wp_upload_dir(null, false);
    $excluded = [
        mozzy_assistance_backup_directory(),
        wp_normalize_path(WP_CONTENT_DIR.'/cache'),
        wp_normalize_path(WP_CONTENT_DIR.'/upgrade'),
    ];
    if (empty($uploads['error']) && ! empty($uploads['basedir'])) {
        $excluded[] = wp_normalize_path(trailingslashit($uploads['basedir']).'cache');
    }

    foreach ($excluded as $directory) {
        if ($path === $directory || strpos($path, trailingslashit($directory)) === 0) {
            return true;
        }
    }

    return false;
}

function mozzy_assistance_backup_access_token()
{
    $settings = mozzy_assistance_backup_settings();
    $access_token = mozzy_assistance_backup_decrypt($settings['google_access_token']);

    if ($access_token !== '' && (int) $settings['google_token_expires'] > time() + 120) {
        return $access_token;
    }

    $client_secret = mozzy_assistance_backup_decrypt($settings['google_client_secret']);
    $refresh_token = mozzy_assistance_backup_decrypt($settings['google_refresh_token']);
    if ($settings['google_client_id'] === '' || $client_secret === '' || $refresh_token === '') {
        return new WP_Error('mozzy_backup_google', 'Google Drive is not connected. The backup remains stored locally.');
    }

    $response = wp_remote_post('https://oauth2.googleapis.com/token', [
        'timeout' => 30,
        'body' => [
            'client_id' => $settings['google_client_id'],
            'client_secret' => $client_secret,
            'refresh_token' => $refresh_token,
            'grant_type' => 'refresh_token',
        ],
    ]);
    $payload = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 || empty($payload['access_token'])) {
        return new WP_Error('mozzy_backup_google', 'Google Drive rejected the saved authorization. Reconnect Google Drive.');
    }

    $encrypted = mozzy_assistance_backup_encrypt($payload['access_token']);
    if (is_wp_error($encrypted)) {
        return $encrypted;
    }
    mozzy_assistance_backup_update_settings([
        'google_access_token' => $encrypted,
        'google_token_expires' => time() + max(300, (int) ($payload['expires_in'] ?? 3600)),
    ]);

    return $payload['access_token'];
}

function mozzy_assistance_backup_google_request($method, $url, $token, $arguments = [])
{
    $arguments['method'] = $method;
    $arguments['timeout'] = isset($arguments['timeout']) ? $arguments['timeout'] : 60;
    $arguments['redirection'] = isset($arguments['redirection']) ? $arguments['redirection'] : 0;
    $arguments['headers'] = array_merge([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ], isset($arguments['headers']) ? $arguments['headers'] : []);

    return wp_remote_request($url, $arguments);
}

function mozzy_assistance_backup_google_folder($token)
{
    $settings = mozzy_assistance_backup_settings();
    if ($settings['google_folder_id'] !== '') {
        return $settings['google_folder_id'];
    }

    $folder_name = trim((string) $settings['google_folder_name']);
    if ($folder_name === '') {
        $folder_name = 'Mozzy Backups';
    }
    $escaped_folder_name = str_replace(["\\", "'"], ["\\\\", "\\'"], $folder_name);
    $query = "name = '".$escaped_folder_name."' and mimeType = 'application/vnd.google-apps.folder' and trashed = false";
    $response = mozzy_assistance_backup_google_request('GET', add_query_arg([
        'q' => $query,
        'spaces' => 'drive',
        'fields' => 'files(id,name)',
        'pageSize' => 10,
    ], 'https://www.googleapis.com/drive/v3/files'), $token);
    $payload = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);

    if (! empty($payload['files'][0]['id'])) {
        $folder_id = sanitize_text_field($payload['files'][0]['id']);
    } else {
        $response = mozzy_assistance_backup_google_request('POST', 'https://www.googleapis.com/drive/v3/files?fields=id', $token, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode(['name' => $folder_name, 'mimeType' => 'application/vnd.google-apps.folder']),
        ]);
        $payload = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
        if (is_wp_error($response) || ! in_array(wp_remote_retrieve_response_code($response), [200, 201], true) || empty($payload['id'])) {
            return new WP_Error('mozzy_backup_google', 'Google Drive could not create the selected backup folder.');
        }
        $folder_id = sanitize_text_field($payload['id']);
    }

    mozzy_assistance_backup_update_settings(['google_folder_id' => $folder_id]);

    return $folder_id;
}

function mozzy_assistance_backup_google_test_connection()
{
    $token = mozzy_assistance_backup_access_token();
    if (is_wp_error($token)) {
        return $token;
    }
    $folder_id = mozzy_assistance_backup_google_folder($token);
    if (is_wp_error($folder_id)) {
        return $folder_id;
    }
    $response = mozzy_assistance_backup_google_request(
        'GET',
        'https://www.googleapis.com/drive/v3/files/'.rawurlencode($folder_id).'?fields=id,trashed',
        $token,
        ['timeout' => 30]
    );
    $payload = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 || empty($payload['id']) || ! empty($payload['trashed'])) {
        return new WP_Error('mozzy_backup_google', 'Google Drive could not access the selected backup folder. Reconnect Google Drive or choose another folder.');
    }

    return true;
}

function mozzy_assistance_backup_google_upload($path)
{
    $token = mozzy_assistance_backup_access_token();
    if (is_wp_error($token)) {
        return $token;
    }
    $folder_id = mozzy_assistance_backup_google_folder($token);
    if (is_wp_error($folder_id)) {
        return $folder_id;
    }

    $size = filesize($path);
    $sha256 = hash_file('sha256', $path);
    $site_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $metadata = ['name' => basename($path), 'parents' => [$folder_id]];
    if (is_string($sha256)) {
        $metadata['appProperties'] = [
            'mozzyBackup' => '1',
            'mozzySha256' => $sha256,
            'mozzySiteHash' => hash('sha256', $site_host),
            'mozzyConnector' => defined('MOZZY_ASSISTANCE_VERSION') ? MOZZY_ASSISTANCE_VERSION : '',
        ];
        if (substr($path, -4) === '.mzb' && function_exists('mozzy_assistance_encryption_header')) {
            $inspection = mozzy_assistance_encryption_header($path, false);
            if (! is_wp_error($inspection)) {
                $metadata['appProperties']['mozzyEncrypted'] = '1';
                $metadata['appProperties']['mozzyKeyId'] = sanitize_key($inspection['header']['key_id'] ?? '');
            }
        }
    }
    $content_type = substr($path, -4) === '.mzb' ? 'application/octet-stream' : 'application/zip';
    $response = mozzy_assistance_backup_google_request('POST', 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,name,size,md5Checksum,appProperties', $token, [
        'headers' => [
            'Content-Type' => 'application/json; charset=UTF-8',
            'X-Upload-Content-Type' => $content_type,
            'X-Upload-Content-Length' => (string) $size,
        ],
        'body' => wp_json_encode($metadata),
    ]);
    $session = is_wp_error($response) ? '' : wp_remote_retrieve_header($response, 'location');
    if ($session === '') {
        return new WP_Error('mozzy_backup_google', 'Google Drive could not start a resumable upload.');
    }

    $handle = fopen($path, 'rb');
    if (! is_resource($handle)) {
        return new WP_Error('mozzy_backup_google', 'The local backup could not be opened for upload.');
    }

    $offset = 0;
    $transient_failures = 0;
    $chunk_size = 8 * 1024 * 1024;
    $completed = null;
    while ($offset < $size) {
        $length = min($chunk_size, $size - $offset);
        fseek($handle, $offset);
        $chunk = fread($handle, $length);
        if (! is_string($chunk) || strlen($chunk) !== $length) {
            fclose($handle);
            return new WP_Error('mozzy_backup_google', 'The local backup could not be read during upload.');
        }

        $response = mozzy_assistance_backup_google_request('PUT', $session, $token, [
            'timeout' => 120,
            'headers' => [
                'Content-Type' => $content_type,
                'Content-Length' => (string) $length,
                'Content-Range' => 'bytes '.$offset.'-'.($offset + $length - 1).'/'.$size,
            ],
            'body' => $chunk,
        ]);
        unset($chunk);
        $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
        if (in_array($code, [200, 201], true)) {
            $completed = json_decode(wp_remote_retrieve_body($response), true);
            $offset = $size;
        } elseif ($code === 308) {
            $range = wp_remote_retrieve_header($response, 'range');
            $offset = preg_match('/bytes=0-(\d+)/', $range, $matches) ? ((int) $matches[1] + 1) : ($offset + $length);
            $transient_failures = 0;
        } elseif ($code === 0 || $code === 429 || $code >= 500) {
            $transient_failures++;
            if ($transient_failures > 3) {
                fclose($handle);
                return new WP_Error('mozzy_backup_google', 'The Google Drive upload could not resume after three attempts.');
            }

            // Ask Drive which bytes it committed; never assume a failed request
            // was wholly lost, since retrying it can otherwise duplicate data.
            $status_response = mozzy_assistance_backup_google_request('PUT', $session, $token, [
                'timeout' => 30,
                'headers' => [
                    'Content-Length' => '0',
                    'Content-Range' => 'bytes */'.$size,
                ],
                'body' => '',
            ]);
            $status_code = is_wp_error($status_response) ? 0 : wp_remote_retrieve_response_code($status_response);
            if (in_array($status_code, [200, 201], true)) {
                $completed = json_decode(wp_remote_retrieve_body($status_response), true);
                $offset = $size;
            } elseif ($status_code === 308) {
                $range = wp_remote_retrieve_header($status_response, 'range');
                $offset = preg_match('/bytes=0-(\d+)/', $range, $matches) ? ((int) $matches[1] + 1) : 0;
            }
        } else {
            fclose($handle);
            return new WP_Error('mozzy_backup_google', 'Google Drive stopped the upload (HTTP '.$code.').');
        }
    }
    fclose($handle);

    return ! empty($completed['id']) ? $completed : new WP_Error('mozzy_backup_google', 'Google Drive did not confirm the completed upload.');
}

require_once __DIR__.'/s3.php';

/**
 * Registered destinations share a small contract so future providers (for
 * example Backblaze B2 or S3-compatible storage) do not alter the archive job.
 * Third-party extensions can add providers with this WordPress filter. Remote
 * recovery providers expose list_callback() and download_callback($remote,
 * $protected_target_path, $checkpoint_offset); the download callback writes one
 * resumable chunk and returns offset, total, and complete values.
 */
function mozzy_assistance_backup_providers()
{
    $settings = mozzy_assistance_backup_settings();
    $providers = [
        'google_drive' => [
            'label' => 'Google Drive',
            'connected' => mozzy_assistance_backup_decrypt($settings['google_refresh_token']) !== '',
            'upload_callback' => 'mozzy_assistance_backup_google_upload',
            'cleanup_callback' => 'mozzy_assistance_backup_google_cleanup',
            'list_callback' => 'mozzy_assistance_backup_google_list',
            'download_callback' => 'mozzy_assistance_backup_google_download',
        ],
        'backblaze_b2' => [
            'label' => 'Backblaze B2',
            'connected' => mozzy_assistance_s3_connected('backblaze_b2'),
            'upload_callback' => function ($path) { return mozzy_assistance_s3_upload('backblaze_b2', $path); },
            'cleanup_callback' => function () { mozzy_assistance_s3_cleanup('backblaze_b2'); },
            'list_callback' => function () { return mozzy_assistance_s3_list('backblaze_b2'); },
            'download_callback' => function ($remote, $target, $offset) { return mozzy_assistance_s3_download('backblaze_b2', $remote, $target, $offset); },
        ],
        's3_compatible' => [
            'label' => 'S3-compatible storage',
            'connected' => mozzy_assistance_s3_connected('s3_compatible'),
            'upload_callback' => function ($path) { return mozzy_assistance_s3_upload('s3_compatible', $path); },
            'cleanup_callback' => function () { mozzy_assistance_s3_cleanup('s3_compatible'); },
            'list_callback' => function () { return mozzy_assistance_s3_list('s3_compatible'); },
            'download_callback' => function ($remote, $target, $offset) { return mozzy_assistance_s3_download('s3_compatible', $remote, $target, $offset); },
        ],
    ];

    return apply_filters('mozzy_assistance_backup_providers', $providers);
}

function mozzy_assistance_backup_upload_destinations($path)
{
    $results = [];
    $errors = [];

    foreach ((array) mozzy_assistance_backup_providers() as $key => $provider) {
        if (empty($provider['connected']) || empty($provider['upload_callback']) || ! is_callable($provider['upload_callback'])) {
            continue;
        }

        $label = sanitize_text_field(isset($provider['label']) ? $provider['label'] : $key);
        mozzy_assistance_backup_status('uploading', 'Local backup verified. Uploading it to '.$label.'…');
        $result = call_user_func($provider['upload_callback'], $path);

        if (is_wp_error($result)) {
            $errors[$key] = $result->get_error_message();
        } else {
            $results[$key] = $result;
        }
    }

    return ['results' => $results, 'errors' => $errors];
}

function mozzy_assistance_backup_google_cleanup()
{
    $settings = mozzy_assistance_backup_settings();
    $token = mozzy_assistance_backup_access_token();
    if (is_wp_error($token) || $settings['google_folder_id'] === '') {
        return;
    }

    $retention = max(1, min(30, (int) $settings['retention']));
    $query = "'".str_replace("'", "\\'", $settings['google_folder_id'])."' in parents and trashed = false";
    $response = mozzy_assistance_backup_google_request('GET', add_query_arg([
        'q' => $query,
        'spaces' => 'drive',
        'orderBy' => 'createdTime desc',
        'fields' => 'files(id,name,createdTime,appProperties)',
        'pageSize' => 100,
    ], 'https://www.googleapis.com/drive/v3/files'), $token);
    $payload = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    $site_hash = hash('sha256', strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST)));
    $site_prefix = 'mozzy-'.sanitize_title((string) wp_parse_url(home_url('/'), PHP_URL_HOST)).'-';
    $site_files = array_values(array_filter((array) ($payload['files'] ?? []), function ($file) use ($site_hash, $site_prefix) {
        $properties = isset($file['appProperties']) && is_array($file['appProperties']) ? $file['appProperties'] : [];
        if (! empty($properties['mozzySiteHash'])) {
            return hash_equals($site_hash, (string) $properties['mozzySiteHash']);
        }

        return strpos((string) ($file['name'] ?? ''), $site_prefix) === 0;
    }));
    foreach (array_slice($site_files, $retention) as $file) {
        if (! empty($file['id'])) {
            mozzy_assistance_backup_google_request('DELETE', 'https://www.googleapis.com/drive/v3/files/'.rawurlencode($file['id']), $token);
        }
    }
}

function mozzy_assistance_backup_cleanup($successful_providers = [])
{
    $settings = mozzy_assistance_backup_settings();
    $retention = max(1, min(30, (int) $settings['retention']));
    $local = [];
    foreach (mozzy_assistance_backup_storage_directories() as $storage_directory) {
        $local = array_merge(
            $local,
            glob($storage_directory.'/mozzy-*.zip') ?: [],
            glob($storage_directory.'/mozzy-*.mzb') ?: []
        );
    }
    if (is_array($local) && count($local) > $retention) {
        usort($local, function ($first, $second) { return filemtime($second) - filemtime($first); });
        $restore_request = get_option('mozzy_assistance_restore_request', null);
        $pinned_restore_source = is_array($restore_request) ? ($restore_request['source_filename'] ?? '') : '';
        $expired = array_slice($local, $retention);
        foreach ($expired as $old_backup) {
            if ($pinned_restore_source !== '' && basename($old_backup) === $pinned_restore_source) {
                continue;
            }
            wp_delete_file($old_backup);
        }
    }

    $providers = (array) mozzy_assistance_backup_providers();
    foreach ((array) $successful_providers as $key) {
        if (! empty($providers[$key]['cleanup_callback']) && is_callable($providers[$key]['cleanup_callback'])) {
            call_user_func($providers[$key]['cleanup_callback']);
        }
    }
}

require_once __DIR__.'/encryption.php';
require_once __DIR__.'/background.php';
require_once __DIR__.'/restore.php';
require_once __DIR__.'/updates.php';
require_once __DIR__.'/recovery.php';

function mozzy_assistance_backup_redirect()
{
    wp_safe_redirect(mozzy_assistance_backup_admin_url());
    exit;
}

add_action('admin_post_mozzy_assistance_backup_settings', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to configure backups.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_backup_settings');
    if (mozzy_assistance_backup_managed_policy()) {
        $managed_encryption = isset($_POST['backup_encryption']) ? 'yes' : 'no';
        if ($managed_encryption === 'yes' && (empty(mozzy_assistance_encryption_keyring()['current']) || ! mozzy_assistance_encryption_available())) {
            mozzy_assistance_set_notice('error', 'Generate and download a recovery key and enable PHP sodium before turning on backup encryption.');
            mozzy_assistance_backup_redirect();
        }
        mozzy_assistance_backup_update_settings(['encryption' => $managed_encryption]);
        mozzy_assistance_set_notice('success', 'Local backup encryption setting saved. The schedule remains managed in Mozzy.au.');
        mozzy_assistance_backup_redirect();
    }
    $old = mozzy_assistance_backup_settings();
    $client_id = isset($_POST['google_client_id']) ? sanitize_text_field(wp_unslash($_POST['google_client_id'])) : $old['google_client_id'];
    $client_secret_input = isset($_POST['google_client_secret']) ? sanitize_text_field(wp_unslash($_POST['google_client_secret'])) : '';
    $client_secret = $old['google_client_secret'];
    if ($client_secret_input !== '') {
        $client_secret = mozzy_assistance_backup_encrypt($client_secret_input);
        if (is_wp_error($client_secret)) {
            mozzy_assistance_set_notice('error', $client_secret->get_error_message());
            mozzy_assistance_backup_redirect();
        }
    }

    $schedule = isset($_POST['backup_schedule']) ? sanitize_key(wp_unslash($_POST['backup_schedule'])) : 'weekly';
    $encryption = isset($_POST['backup_encryption']) ? 'yes' : 'no';
    if ($encryption === 'yes' && (empty(mozzy_assistance_encryption_keyring()['current']) || ! mozzy_assistance_encryption_available())) {
        mozzy_assistance_set_notice('error', 'Generate and download a recovery key and enable PHP sodium before turning on backup encryption.');
        mozzy_assistance_backup_redirect();
    }
    $preset = isset($_POST['backup_preset']) ? sanitize_key(wp_unslash($_POST['backup_preset'])) : 'full';
    $scope = mozzy_assistance_backup_normalize_scope([
        'backup_preset' => $preset,
        'database' => isset($_POST['backup_database']) ? 'yes' : 'no',
        'uploads' => isset($_POST['backup_uploads']) ? 'yes' : 'no',
        'plugins' => isset($_POST['backup_plugins']) ? 'yes' : 'no',
        'plugin_scope' => isset($_POST['backup_plugin_scope']) ? sanitize_key(wp_unslash($_POST['backup_plugin_scope'])) : 'all',
        'themes' => isset($_POST['backup_themes']) ? 'yes' : 'no',
        'theme_scope' => isset($_POST['backup_theme_scope']) ? sanitize_key(wp_unslash($_POST['backup_theme_scope'])) : 'all',
        'wordpress_core' => isset($_POST['backup_wordpress_core']) ? 'yes' : 'no',
        'other_content' => isset($_POST['backup_other_content']) ? 'yes' : 'no',
    ]);
    if ($scope['database'] !== 'yes' && $scope['files'] !== 'yes') {
        mozzy_assistance_set_notice('error', 'Select at least one database or file component to back up.');
        mozzy_assistance_backup_redirect();
    }
    mozzy_assistance_backup_update_settings(array_merge([
        'enabled' => isset($_POST['backup_enabled']) ? 'yes' : 'no',
        'schedule' => in_array($schedule, ['daily', 'weekly'], true) ? $schedule : 'weekly',
        'retention' => max(1, min(30, absint($_POST['backup_retention'] ?? 4))),
        'encryption' => $encryption,
        'google_client_id' => $client_id,
        'google_client_secret' => $client_secret,
    ], $scope));
    mozzy_assistance_backup_schedule();
    mozzy_assistance_set_notice('success', 'Backup settings saved.');
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_backup_destination_settings', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to configure backup destinations.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_backup_destination_settings');
    $old = mozzy_assistance_backup_settings();
    $client_id = isset($_POST['google_client_id']) ? sanitize_text_field(wp_unslash($_POST['google_client_id'])) : '';
    $client_secret_input = isset($_POST['google_client_secret']) ? sanitize_text_field(wp_unslash($_POST['google_client_secret'])) : '';
    $folder_name = isset($_POST['google_folder_name']) ? sanitize_text_field(wp_unslash($_POST['google_folder_name'])) : 'Mozzy Backups';
    $folder_name = $folder_name !== '' ? $folder_name : 'Mozzy Backups';
    $client_secret = $old['google_client_secret'];
    if ($client_secret_input !== '') {
        $client_secret = mozzy_assistance_backup_encrypt($client_secret_input);
        if (is_wp_error($client_secret)) {
            mozzy_assistance_set_notice('error', $client_secret->get_error_message());
            mozzy_assistance_backup_redirect();
        }
    }

    mozzy_assistance_backup_update_settings([
        'google_client_id' => $client_id,
        'google_client_secret' => $client_secret,
        'google_folder_name' => $folder_name,
        'google_folder_id' => $folder_name === $old['google_folder_name'] ? $old['google_folder_id'] : '',
    ]);
    mozzy_assistance_set_notice('success', 'Google Drive settings saved. You can now connect the backup destination.');
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_object_storage_settings', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to configure backup destinations.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_object_storage_settings');
    $provider = isset($_POST['storage_provider']) ? sanitize_key(wp_unslash($_POST['storage_provider'])) : '';
    if (! in_array($provider, ['backblaze_b2', 's3_compatible'], true)) {
        mozzy_assistance_set_notice('error', 'Select a supported object-storage provider.');
        mozzy_assistance_backup_redirect();
    }
    $prefix = mozzy_assistance_s3_setting_prefix($provider);
    $old = mozzy_assistance_backup_settings();
    $endpoint = isset($_POST['storage_endpoint']) ? esc_url_raw(sanitize_text_field(wp_unslash($_POST['storage_endpoint']))) : '';
    $endpoint_parts = wp_parse_url($endpoint);
    if ($endpoint !== '' && (! is_array($endpoint_parts) || ($endpoint_parts['scheme'] ?? '') !== 'https' || empty($endpoint_parts['host']) || ! empty($endpoint_parts['user']) || ! empty($endpoint_parts['pass']) || ! empty($endpoint_parts['query']) || ! empty($endpoint_parts['fragment']) || ! in_array($endpoint_parts['path'] ?? '', ['', '/'], true))) {
        mozzy_assistance_set_notice('error', 'The storage endpoint must be a public HTTPS URL without credentials, query, or fragment.');
        mozzy_assistance_backup_redirect();
    }
    $secret_input = isset($_POST['storage_secret_key']) ? sanitize_text_field(wp_unslash($_POST['storage_secret_key'])) : '';
    $secret = $old[$prefix.'secret_key'];
    if ($secret_input !== '') {
        $secret = mozzy_assistance_backup_encrypt($secret_input);
        if (is_wp_error($secret)) {
            mozzy_assistance_set_notice('error', $secret->get_error_message());
            mozzy_assistance_backup_redirect();
        }
    }
    mozzy_assistance_backup_update_settings([
        $prefix.'endpoint' => rtrim($endpoint, '/'),
        $prefix.'region' => sanitize_text_field(wp_unslash($_POST['storage_region'] ?? '')),
        $prefix.'bucket' => sanitize_text_field(wp_unslash($_POST['storage_bucket'] ?? '')),
        $prefix.'path' => trim(sanitize_text_field(wp_unslash($_POST['storage_path'] ?? 'Mozzy Backups')), '/ '),
        $prefix.'access_key' => sanitize_text_field(wp_unslash($_POST['storage_access_key'] ?? '')),
        $prefix.'secret_key' => $secret,
    ]);
    mozzy_assistance_set_notice('success', ($provider === 'backblaze_b2' ? 'Backblaze B2' : 'S3-compatible storage').' settings saved. New backups will use this destination.');
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_object_storage_disconnect', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to disconnect backup destinations.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_object_storage_disconnect');
    $provider = isset($_POST['storage_provider']) ? sanitize_key(wp_unslash($_POST['storage_provider'])) : '';
    if (! in_array($provider, ['backblaze_b2', 's3_compatible'], true)) {
        mozzy_assistance_set_notice('error', 'Select a supported object-storage provider.');
        mozzy_assistance_backup_redirect();
    }
    $prefix = mozzy_assistance_s3_setting_prefix($provider);
    mozzy_assistance_backup_update_settings([
        $prefix.'endpoint' => '',
        $prefix.'region' => $provider === 'backblaze_b2' ? '' : 'us-east-1',
        $prefix.'bucket' => '',
        $prefix.'path' => 'Mozzy Backups',
        $prefix.'access_key' => '',
        $prefix.'secret_key' => '',
    ]);
    mozzy_assistance_set_notice('success', ($provider === 'backblaze_b2' ? 'Backblaze B2' : 'S3-compatible storage').' disconnected. Existing remote backups were not deleted.');
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_backup_test_destination', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to test backup destinations.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_backup_test_destination');
    $provider = isset($_POST['backup_destination']) ? sanitize_key(wp_unslash($_POST['backup_destination'])) : '';
    $labels = [
        'local' => 'Local Storage',
        'google_drive' => 'Google Drive',
        'backblaze_b2' => 'Backblaze B2',
        's3_compatible' => 'S3-compatible storage',
    ];
    if (! isset($labels[$provider])) {
        mozzy_assistance_set_notice('error', 'Select a supported backup destination to test.');
        mozzy_assistance_backup_redirect();
    }

    if ($provider === 'local') {
        $result = mozzy_assistance_backup_prepare_directory();
    } elseif ($provider === 'google_drive') {
        $result = mozzy_assistance_backup_google_test_connection();
    } else {
        $result = mozzy_assistance_s3_test_connection($provider);
    }

    mozzy_assistance_set_notice(
        is_wp_error($result) ? 'error' : 'success',
        is_wp_error($result) ? $result->get_error_message() : $labels[$provider].' connection tested successfully.'
    );
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_backup_now', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to run backups.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_backup_now');
    $result = mozzy_assistance_backup_run();
    mozzy_assistance_set_notice(is_wp_error($result) ? 'error' : 'success', is_wp_error($result) ? $result->get_error_message() : 'Background backup started. Progress will continue through WP-Cron.');
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_backup_job_action', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage backup jobs.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_backup_job_action');
    $job = mozzy_assistance_backup_job();
    $action = isset($_POST['backup_job_action']) ? sanitize_key(wp_unslash($_POST['backup_job_action'])) : '';
    if (! $job) {
        mozzy_assistance_set_notice('error', 'No background backup is currently running.');
    } elseif ($action === 'cancel') {
        $job['cancel_requested'] = true;
        mozzy_assistance_backup_job_save($job);
        wp_clear_scheduled_hook('mozzy_assistance_backup_process');
        mozzy_assistance_backup_process();
        mozzy_assistance_set_notice('success', 'Background backup cancelled. Its temporary files were removed.');
    } else {
        wp_clear_scheduled_hook('mozzy_assistance_backup_process');
        mozzy_assistance_backup_process();
        mozzy_assistance_set_notice('success', 'The background backup completed another batch and will continue automatically.');
    }
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_backup_download', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to download backups.', 'mozzy-assistance'));
    }
    $filename = isset($_GET['file']) ? sanitize_file_name(wp_unslash($_GET['file'])) : '';
    check_admin_referer('mozzy_assistance_backup_download_'.$filename);
    $history = (array) get_option('mozzy_assistance_backup_history', []);
    $allowed = array_filter(array_map(function ($item) {
        return is_array($item) && isset($item['filename']) ? $item['filename'] : '';
    }, $history));
    $path = mozzy_assistance_backup_existing_file($filename);

    if ($filename === '' || ! in_array($filename, $allowed, true) || $path === false) {
        wp_die(esc_html__('That backup is no longer available.', 'mozzy-assistance'), '', ['response' => 404]);
    }

    nocache_headers();
    header('Content-Type: '.(substr($filename, -4) === '.mzb' ? 'application/octet-stream' : 'application/zip'));
    header('Content-Disposition: attachment; filename="'.basename($path).'"');
    header('Content-Length: '.filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
});

add_action('admin_post_mozzy_assistance_google_connect', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to connect Google Drive.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_google_connect');
    $settings = mozzy_assistance_backup_settings();
    if ($settings['google_client_id'] === '' || mozzy_assistance_backup_decrypt($settings['google_client_secret']) === '') {
        mozzy_assistance_set_notice('error', 'Save a Google OAuth client ID and secret before connecting Drive.');
        mozzy_assistance_backup_redirect();
    }
    try {
        $state = mozzy_assistance_base64url(random_bytes(32));
    } catch (Exception $exception) {
        mozzy_assistance_set_notice('error', 'WordPress could not start secure Google authorization.');
        mozzy_assistance_backup_redirect();
    }
    set_transient('mozzy_assistance_google_'.$state, get_current_user_id(), 10 * MINUTE_IN_SECONDS);
    $redirect_uri = admin_url('admin-post.php?action=mozzy_assistance_google_callback');
    wp_safe_redirect(add_query_arg([
        'client_id' => $settings['google_client_id'],
        'redirect_uri' => $redirect_uri,
        'response_type' => 'code',
        'scope' => 'https://www.googleapis.com/auth/drive.file',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'include_granted_scopes' => 'true',
        'state' => $state,
    ], 'https://accounts.google.com/o/oauth2/v2/auth'));
    exit;
});

// Google OAuth uses an expiring, single-use random state tied to the current administrator.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
add_action('admin_post_mozzy_assistance_google_callback', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to connect Google Drive.', 'mozzy-assistance'));
    }
    $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
    $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
    $user_id = $state !== '' ? get_transient('mozzy_assistance_google_'.$state) : false;
    if ((int) $user_id !== get_current_user_id() || $code === '') {
        mozzy_assistance_set_notice('error', 'Google Drive authorization expired or was cancelled.');
        mozzy_assistance_backup_redirect();
    }
    delete_transient('mozzy_assistance_google_'.$state);
    $settings = mozzy_assistance_backup_settings();
    $response = wp_remote_post('https://oauth2.googleapis.com/token', [
        'timeout' => 30,
        'body' => [
            'code' => $code,
            'client_id' => $settings['google_client_id'],
            'client_secret' => mozzy_assistance_backup_decrypt($settings['google_client_secret']),
            'redirect_uri' => admin_url('admin-post.php?action=mozzy_assistance_google_callback'),
            'grant_type' => 'authorization_code',
        ],
    ]);
    $payload = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    if (is_wp_error($response) || empty($payload['refresh_token']) || empty($payload['access_token'])) {
        mozzy_assistance_set_notice('error', 'Google Drive did not return durable backup access. Try connecting again.');
        mozzy_assistance_backup_redirect();
    }
    $refresh = mozzy_assistance_backup_encrypt($payload['refresh_token']);
    $access = mozzy_assistance_backup_encrypt($payload['access_token']);
    if (is_wp_error($refresh) || is_wp_error($access)) {
        mozzy_assistance_set_notice('error', 'Google credentials could not be encrypted on this server.');
        mozzy_assistance_backup_redirect();
    }
    mozzy_assistance_backup_update_settings([
        'google_refresh_token' => $refresh,
        'google_access_token' => $access,
        'google_token_expires' => time() + max(300, (int) ($payload['expires_in'] ?? 3600)),
        'google_folder_id' => '',
    ]);
    mozzy_assistance_set_notice('success', 'Google Drive connected with file-only access.');
    mozzy_assistance_backup_redirect();
});
// phpcs:enable WordPress.Security.NonceVerification.Recommended

add_action('admin_post_mozzy_assistance_google_disconnect', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to disconnect Google Drive.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_google_disconnect');
    $settings = mozzy_assistance_backup_settings();
    $token = mozzy_assistance_backup_decrypt($settings['google_refresh_token']);
    if ($token !== '') {
        wp_remote_post('https://oauth2.googleapis.com/revoke', ['timeout' => 15, 'body' => ['token' => $token]]);
    }
    mozzy_assistance_backup_update_settings([
        'google_refresh_token' => '',
        'google_access_token' => '',
        'google_token_expires' => 0,
        'google_folder_id' => '',
    ]);
    mozzy_assistance_set_notice('success', 'Google Drive authorization removed. Existing Drive backups were not deleted.');
    mozzy_assistance_backup_redirect();
});

function mozzy_assistance_backup_render()
{
    $settings = mozzy_assistance_backup_settings();
    $scope = mozzy_assistance_backup_normalize_scope($settings);
    $status = (array) get_option('mozzy_assistance_backup_status', []);
    $connected = mozzy_assistance_backup_decrypt($settings['google_refresh_token']) !== '';
    $managed_policy = mozzy_assistance_backup_managed_policy();
    $next = wp_next_scheduled($managed_policy ? 'mozzy_assistance_managed_backup' : 'mozzy_assistance_backup');
    $redirect_uri = admin_url('admin-post.php?action=mozzy_assistance_google_callback');
    $history = array_slice((array) get_option('mozzy_assistance_backup_history', []), 0, 5);
    $providers = (array) mozzy_assistance_backup_providers();
    $connected_provider_labels = array_values(array_map(function ($provider) {
        return $provider['label'];
    }, array_filter($providers, function ($provider) {
        return ! empty($provider['connected']);
    })));
    $job = mozzy_assistance_backup_job();
    $running = is_array($job);
    $restore_job = mozzy_assistance_restore_job();
    $restore_request = get_option('mozzy_assistance_restore_request', null);
    $restore_active = is_array($restore_job) || (is_array($restore_request) && in_array($restore_request['state'] ?? '', ['awaiting_prebackup', 'restoring'], true));
    $protected_update_active = function_exists('mozzy_assistance_protected_update_job') && is_array(mozzy_assistance_protected_update_job());
    $recovery_active = function_exists('mozzy_assistance_recovery_job') && is_array(mozzy_assistance_recovery_job());
    $progress = $running ? mozzy_assistance_backup_job_progress($job) : (int) ($status['progress'] ?? 0);
    ?>
    <section class="mozzy-assistance-backup" aria-labelledby="mozzy-backup-title"<?php echo $running ? ' data-mozzy-auto-refresh' : ''; ?>>
        <h2 id="mozzy-backup-title">Site backups</h2>
        <p>Create a portable ZIP or authenticated encrypted MZB archive containing the database and site files. Archives stay in a protected server folder and can be copied directly to connected off-site storage; Mozzy never receives backup contents, recovery keys, or storage credentials.</p>
        <?php if ($managed_policy) { ?>
            <div class="mozzy-assistance-backup-status">
                <strong>Managed by Mozzy.au</strong><br>
                <?php echo ! empty($managed_policy['enabled']) ? 'Scheduled backups are controlled from the Mozzy project.' : 'Scheduled backups are paused in Mozzy.'; ?>
                <br><small><?php echo esc_html(ucfirst($managed_policy['frequency'] ?? 'scheduled')); ?> · <?php echo esc_html(ucfirst($managed_policy['preset'] ?? 'full')); ?> site · retain <?php echo esc_html((int) ($managed_policy['retention'] ?? 4)); ?> copies</small>
                <?php if ($next) { ?><br><small>Next managed run: <?php echo esc_html(wp_date('j M Y, g:i a', $next)); ?></small><?php } ?>
            </div>
            <p class="mozzy-assistance-help">Destination credentials, recovery keys and restore controls remain on this WordPress website. Change the schedule or request a backup from Mozzy.au.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="mozzy_assistance_backup_settings">
                <?php wp_nonce_field('mozzy_assistance_backup_settings'); ?>
                <label><input type="checkbox" name="backup_encryption" value="1" <?php checked($settings['encryption'], 'yes'); ?>> Encrypt new backups using the locally held recovery key</label>
                <p><button class="button button-secondary" type="submit">Save encryption setting</button></p>
            </form>
        <?php } else { ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="mozzy_assistance_backup_settings">
            <?php wp_nonce_field('mozzy_assistance_backup_settings'); ?>
            <div class="mozzy-assistance-backup-grid">
                <div class="mozzy-assistance-field"><label for="mozzy-backup-schedule">Schedule</label><select id="mozzy-backup-schedule" name="backup_schedule"><option value="daily" <?php selected($settings['schedule'], 'daily'); ?>>Daily</option><option value="weekly" <?php selected($settings['schedule'], 'weekly'); ?>>Weekly</option></select></div>
                <div class="mozzy-assistance-field"><label for="mozzy-backup-retention">Copies to retain</label><input id="mozzy-backup-retention" type="number" min="1" max="30" name="backup_retention" value="<?php echo esc_attr($settings['retention']); ?>"></div>
                <fieldset class="mozzy-assistance-backup-contents">
                    <legend>What to back up</legend>
                    <div class="mozzy-assistance-field mozzy-assistance-backup-preset"><label for="mozzy-backup-preset">Backup preset</label><select id="mozzy-backup-preset" name="backup_preset" data-mozzy-backup-preset><option value="full" <?php selected($scope['backup_preset'], 'full'); ?>>Full site (recommended)</option><option value="essential" <?php selected($scope['backup_preset'], 'essential'); ?>>Essential files</option><option value="custom" <?php selected($scope['backup_preset'], 'custom'); ?>>Custom</option></select><span class="mozzy-assistance-help">Choose Custom to control individual components.</span></div>
                    <div class="mozzy-assistance-backup-components" data-mozzy-backup-components>
                        <label class="mozzy-assistance-backup-component"><span><input type="checkbox" name="backup_database" value="1" <?php checked($scope['database'], 'yes'); ?> data-mozzy-backup-component> <strong>Database</strong></span><small>Posts, pages, users, settings, and plugin data.</small></label>
                        <label class="mozzy-assistance-backup-component"><span><input type="checkbox" name="backup_uploads" value="1" <?php checked($scope['uploads'], 'yes'); ?> data-mozzy-backup-component> <strong>Media uploads</strong></span><small>Images, videos, documents, and generated media.</small></label>
                        <div class="mozzy-assistance-backup-component"><label><input type="checkbox" name="backup_plugins" value="1" <?php checked($scope['plugins'], 'yes'); ?> data-mozzy-backup-component data-mozzy-scope-toggle="plugin"> <strong>Plugins</strong></label><select name="backup_plugin_scope" aria-label="Plugins to back up" data-mozzy-scope-select="plugin"><option value="all" <?php selected($scope['plugin_scope'], 'all'); ?>>All installed plugins</option><option value="active" <?php selected($scope['plugin_scope'], 'active'); ?>>Active plugins only</option></select></div>
                        <div class="mozzy-assistance-backup-component"><label><input type="checkbox" name="backup_themes" value="1" <?php checked($scope['themes'], 'yes'); ?> data-mozzy-backup-component data-mozzy-scope-toggle="theme"> <strong>Themes</strong></label><select name="backup_theme_scope" aria-label="Themes to back up" data-mozzy-scope-select="theme"><option value="all" <?php selected($scope['theme_scope'], 'all'); ?>>All installed themes</option><option value="active" <?php selected($scope['theme_scope'], 'active'); ?>>Active theme and parent only</option></select></div>
                        <label class="mozzy-assistance-backup-component"><span><input type="checkbox" name="backup_wordpress_core" value="1" <?php checked($scope['wordpress_core'], 'yes'); ?> data-mozzy-backup-component> <strong>WordPress core</strong></span><small>Preserves the installed WordPress version for full recovery.</small></label>
                        <label class="mozzy-assistance-backup-component"><span><input type="checkbox" name="backup_other_content" value="1" <?php checked($scope['other_content'], 'yes'); ?> data-mozzy-backup-component> <strong>Other wp-content files</strong></span><small>Must-use plugins, languages, and custom directories.</small></label>
                    </div>
                </fieldset>
                <div class="mozzy-assistance-checks">
                    <label><input type="checkbox" name="backup_enabled" value="1" <?php checked($settings['enabled'], 'yes'); ?>> Run scheduled backups</label>
                    <label><input type="checkbox" name="backup_encryption" value="1" <?php checked($settings['encryption'], 'yes'); ?>> Encrypt new backups</label>
                </div>
            </div>
            <p><button class="button button-secondary" type="submit">Save backup settings</button></p>
        </form>
        <?php } ?>
        <h3 class="mozzy-assistance-destination-heading">Backup destinations</h3>
        <?php $local_directory = mozzy_assistance_backup_directory(); ?>
        <details class="mozzy-assistance-destination" data-mozzy-destination>
            <summary>
                <span class="mozzy-assistance-destination-provider" aria-label="Local Storage">
                    <span class="mozzy-assistance-local-logo" aria-hidden="true"><strong>LOCAL</strong><small>STORAGE</small></span>
                    <span class="screen-reader-text">Local Storage</span>
                </span>
                <span class="mozzy-assistance-destination-status is-connected">Available</span>
            </summary>
            <div class="mozzy-assistance-destination-body">
                <p>Every backup is retained in protected local storage before any off-site copy is uploaded.</p>
                <div class="mozzy-assistance-backup-grid">
                    <div class="mozzy-assistance-field"><label>Protected location</label><code><?php echo esc_html($local_directory); ?></code><span class="mozzy-assistance-help">Direct web access is blocked. Local copies follow the retention setting above.</span></div>
                </div>
                <div class="mozzy-assistance-destination-action">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-test><input type="hidden" name="action" value="mozzy_assistance_backup_test_destination"><input type="hidden" name="backup_destination" value="local"><?php wp_nonce_field('mozzy_assistance_backup_test_destination'); ?><button class="button button-secondary" type="submit">Test Local Storage</button></form>
                </div>
            </div>
        </details>
        <details class="mozzy-assistance-destination" data-mozzy-destination>
            <summary>
                <span class="mozzy-assistance-destination-provider" aria-label="Google Drive">
                    <img class="mozzy-assistance-provider-logo is-google-drive" src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/google-drive.webp'); ?>" alt="" width="181" height="30">
                    <span class="screen-reader-text">Google Drive</span>
                </span>
                <span class="mozzy-assistance-destination-status <?php echo $connected ? 'is-connected' : ''; ?>" data-mozzy-destination-status><?php echo $connected ? 'Connected' : 'Not connected'; ?></span>
            </summary>
            <div class="mozzy-assistance-destination-body">
                <p><?php echo $connected ? 'New backups are saved locally and uploaded directly to Google Drive.' : 'Add Google OAuth credentials, then connect Drive to keep an off-site copy of each backup.'; ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="mozzy_assistance_backup_destination_settings">
                    <?php wp_nonce_field('mozzy_assistance_backup_destination_settings'); ?>
                    <div class="mozzy-assistance-backup-grid">
                        <div class="mozzy-assistance-field"><label for="mozzy-google-client">Google OAuth client ID</label><input id="mozzy-google-client" type="text" name="google_client_id" value="<?php echo esc_attr($settings['google_client_id']); ?>" autocomplete="off"></div>
                        <div class="mozzy-assistance-field"><label for="mozzy-google-secret">Google OAuth client secret</label><input id="mozzy-google-secret" type="password" name="google_client_secret" value="" placeholder="<?php echo $settings['google_client_secret'] !== '' ? 'Saved — leave blank to keep' : ''; ?>" autocomplete="new-password"></div>
                        <div class="mozzy-assistance-field"><label for="mozzy-google-folder">Folder in Google Drive</label><input id="mozzy-google-folder" type="text" name="google_folder_name" value="<?php echo esc_attr($settings['google_folder_name']); ?>" placeholder="Mozzy Backups"><span class="mozzy-assistance-help">Mozzy will create or reuse this folder in My Drive.</span></div>
                    </div>
                    <span class="mozzy-assistance-help">Create a Web application OAuth client in Google Cloud, enable the Drive API, and add this authorized redirect URI: <code><?php echo esc_html($redirect_uri); ?></code></span>
                    <p><button class="button button-secondary" type="submit">Save destination settings</button></p>
                </form>
                <div class="mozzy-assistance-destination-action">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-test><input type="hidden" name="action" value="mozzy_assistance_backup_test_destination"><input type="hidden" name="backup_destination" value="google_drive"><?php wp_nonce_field('mozzy_assistance_backup_test_destination'); ?><button class="button button-secondary" type="submit">Test Google Drive</button></form>
                    <?php if ($connected) { ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_google_disconnect"><?php wp_nonce_field('mozzy_assistance_google_disconnect'); ?><button class="button button-secondary" type="submit">Disconnect Google Drive</button></form>
                    <?php } else { ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-connect><input type="hidden" name="action" value="mozzy_assistance_google_connect"><?php wp_nonce_field('mozzy_assistance_google_connect'); ?><button class="button button-secondary" type="submit" <?php disabled($settings['google_client_id'] === '' || $settings['google_client_secret'] === ''); ?>>Connect Google Drive</button></form>
                    <?php } ?>
                </div>
            </div>
        </details>
        <?php foreach ([
            'backblaze_b2' => ['name' => 'Backblaze B2', 'prefix' => 'b2_', 'region' => 'us-west-004', 'key_label' => 'Application key ID', 'secret_label' => 'Application key'],
            's3_compatible' => ['name' => 'S3-compatible storage', 'prefix' => 's3_', 'region' => 'us-east-1', 'key_label' => 'Access key ID', 'secret_label' => 'Secret access key'],
        ] as $storage_key => $storage) {
            $storage_connected = ! empty($providers[$storage_key]['connected']);
            $storage_prefix = $storage['prefix']; ?>
            <details class="mozzy-assistance-destination" data-mozzy-destination>
                <summary>
                    <span class="mozzy-assistance-destination-provider" aria-label="<?php echo esc_attr($storage['name']); ?>">
                        <img class="mozzy-assistance-provider-logo <?php echo $storage_key === 'backblaze_b2' ? 'is-backblaze' : 'is-s3'; ?>" src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/'.($storage_key === 'backblaze_b2' ? 'backblaze.webp' : 'amazon-s3.webp')); ?>" alt="" <?php echo $storage_key === 'backblaze_b2' ? 'width="117" height="28"' : 'width="82" height="34"'; ?>>
                        <span class="screen-reader-text"><?php echo esc_html($storage['name']); ?></span>
                    </span>
                    <span class="mozzy-assistance-destination-status <?php echo $storage_connected ? 'is-connected' : ''; ?>"><?php echo $storage_connected ? 'Configured' : 'Not configured'; ?></span>
                </summary>
                <div class="mozzy-assistance-destination-body">
                    <p><?php echo $storage_key === 'backblaze_b2' ? 'Enter the regional HTTPS endpoint supplied by Backblaze and use a bucket-restricted application key with list, read, write, and delete file permissions.' : 'Enter the HTTPS endpoint supplied by Amazon S3, Cloudflare R2, Wasabi, DigitalOcean Spaces, or another service that supports S3 Signature Version 4.'; ?></p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-save>
                        <input type="hidden" name="action" value="mozzy_assistance_object_storage_settings"><input type="hidden" name="storage_provider" value="<?php echo esc_attr($storage_key); ?>"><?php wp_nonce_field('mozzy_assistance_object_storage_settings'); ?>
                        <div class="mozzy-assistance-backup-grid">
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-endpoint">Endpoint URL</label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-endpoint" type="text" name="storage_endpoint" value="<?php echo esc_attr($settings[$storage_prefix.'endpoint']); ?>" placeholder="Provider HTTPS endpoint" autocomplete="off"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-region">Region</label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-region" type="text" name="storage_region" value="<?php echo esc_attr($settings[$storage_prefix.'region']); ?>" placeholder="<?php echo esc_attr($storage['region']); ?>" autocomplete="off"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-bucket">Bucket</label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-bucket" type="text" name="storage_bucket" value="<?php echo esc_attr($settings[$storage_prefix.'bucket']); ?>" autocomplete="off"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-path">Folder path</label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-path" type="text" name="storage_path" value="<?php echo esc_attr($settings[$storage_prefix.'path']); ?>" placeholder="Mozzy Backups"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-access-key"><?php echo esc_html($storage['key_label']); ?></label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-access-key" type="text" name="storage_access_key" value="<?php echo esc_attr($settings[$storage_prefix.'access_key']); ?>" autocomplete="off"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-secret-key"><?php echo esc_html($storage['secret_label']); ?></label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-secret-key" type="password" name="storage_secret_key" value="" placeholder="<?php echo $settings[$storage_prefix.'secret_key'] !== '' ? 'Saved — leave blank to keep' : ''; ?>" autocomplete="new-password"></div>
                        </div>
                        <p><button class="button button-secondary" type="submit">Save <?php echo esc_html($storage['name']); ?> settings</button></p>
                    </form>
                    <div class="mozzy-assistance-destination-action">
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-test><input type="hidden" name="action" value="mozzy_assistance_backup_test_destination"><input type="hidden" name="backup_destination" value="<?php echo esc_attr($storage_key); ?>"><?php wp_nonce_field('mozzy_assistance_backup_test_destination'); ?><button class="button button-secondary" type="submit">Test <?php echo esc_html($storage['name']); ?></button></form>
                        <?php if ($storage_connected) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_object_storage_disconnect"><input type="hidden" name="storage_provider" value="<?php echo esc_attr($storage_key); ?>"><?php wp_nonce_field('mozzy_assistance_object_storage_disconnect'); ?><button class="button button-secondary" type="submit">Disconnect <?php echo esc_html($storage['name']); ?></button></form><?php } ?>
                    </div>
                </div>
            </details>
        <?php } ?>
        <?php mozzy_assistance_encryption_render(); ?>
        <div class="mozzy-assistance-backup-status"><strong><?php echo $connected_provider_labels !== [] ? 'Off-site: '.esc_html(implode(', ', $connected_provider_labels)) : 'Local backups only'; ?></strong><br><?php echo ! empty($status['message']) ? esc_html($status['message']) : 'No backup has run yet.'; ?><?php if ($running) { ?><progress max="100" value="<?php echo esc_attr($progress); ?>" aria-label="Backup progress: <?php echo esc_attr($progress); ?> percent"></progress><small><?php echo esc_html(ucfirst($job['phase'])); ?> · <?php echo esc_html($progress); ?>%</small><?php } ?><?php echo $next ? '<br><small>Next scheduled run: '.esc_html(wp_date('j M Y, g:i a', $next)).'</small>' : ''; ?></div>
        <div class="mozzy-assistance-backup-actions">
            <?php if (! $managed_policy || $running) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_backup_now"><?php wp_nonce_field('mozzy_assistance_backup_now'); ?><button class="button button-primary" type="submit" data-mozzy-backup-now <?php disabled($running || $restore_active || $protected_update_active || $recovery_active); ?>><?php echo $running ? 'Backup running' : 'Back up now'; ?></button></form><?php } ?>
            <?php if ($running) { ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_backup_job_action"><input type="hidden" name="backup_job_action" value="resume"><?php wp_nonce_field('mozzy_assistance_backup_job_action'); ?><button class="button button-secondary" type="submit">Continue now</button></form>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_backup_job_action"><input type="hidden" name="backup_job_action" value="cancel"><?php wp_nonce_field('mozzy_assistance_backup_job_action'); ?><button class="button button-secondary" type="submit">Cancel backup</button></form>
            <?php } ?>
        </div>
        <?php if ($history) { ?>
            <h3>Recent verified backups</h3>
            <table class="widefat striped"><thead><tr><th>Created</th><th>Size</th><th>Destination</th><th></th></tr></thead><tbody>
            <?php foreach ($history as $item) {
                $filename = isset($item['filename']) ? sanitize_file_name($item['filename']) : '';
                $download = wp_nonce_url(add_query_arg(['action' => 'mozzy_assistance_backup_download', 'file' => $filename], admin_url('admin-post.php')), 'mozzy_assistance_backup_download_'.$filename);
                $stored_destinations = isset($item['destinations']) && is_array($item['destinations']) ? array_keys($item['destinations']) : [];
                if ($stored_destinations === [] && ! empty($item['drive_id'])) {
                    $stored_destinations[] = 'google_drive';
                }
                $destination_labels = [];
                foreach ($stored_destinations as $provider_key) {
                    $destination_labels[] = isset($providers[$provider_key]['label']) ? $providers[$provider_key]['label'] : ucwords(str_replace('_', ' ', $provider_key));
                }
                $encrypted = ! empty($item['encrypted']) || substr($filename, -4) === '.mzb';
                $destination_text = ($encrypted ? 'Encrypted · ' : '').'Local'.($destination_labels !== [] ? ' + '.implode(', ', $destination_labels) : '');
                $local_available = mozzy_assistance_backup_existing_file($filename) !== false;
                $restore_dialog = 'mozzy-restore-'.substr(sha1($filename), 0, 12);
                ?>
                <tr><td><?php echo esc_html(wp_date('j M Y, g:i a', (int) ($item['created_at'] ?? 0))); ?></td><td><?php echo esc_html(size_format((int) ($item['bytes'] ?? 0), 1)); ?></td><td><?php echo esc_html($destination_text); ?></td><td><?php if ($local_available) { ?><a class="button button-small" href="<?php echo esc_url($download); ?>">Download</a><?php if (! $restore_active && ! $protected_update_active && ! $recovery_active) { ?> <button class="button button-small" type="button" data-open-dialog="<?php echo esc_attr($restore_dialog); ?>">Restore</button><?php } ?><?php } else { ?>Expired<?php } ?></td></tr>
            <?php } ?>
            </tbody></table>
        <?php } ?>
        <?php mozzy_assistance_restore_render($history); ?>
    </section>
    <?php
}
