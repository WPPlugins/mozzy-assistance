<?php
/**
 * Local and Google Drive backups for Geckada.
 *
 * This file intentionally uses only WordPress and PHP APIs so the connector does
 * not ship an SDK that can collide with another plugin's Composer dependencies.
 */
defined('ABSPATH') || exit;
require_once __DIR__.'/google-drive.php';

// Native streams keep large remote uploads and downloads out of PHP memory.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_readfile,WordPress.WP.AlternativeFunctions.file_system_operations_chmod

function mozzy_assistance_backup_settings()
{
    $settings = wp_parse_args((array) get_option('mozzy_assistance_backup_settings', []), [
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
        'excluded_entries' => [],
        'encryption' => 'no',
        'default_destination' => '',
        'google_managed_grant' => '',
        'google_client_id' => '',
        'google_client_secret' => '',
        'google_managed_grant' => '',
        'google_refresh_token' => '',
        'google_access_token' => '',
        'google_token_expires' => 0,
        'google_folder_name' => 'Geckada Backups',
        'google_folder_id' => '',
        'b2_endpoint' => '',
        'b2_region' => '',
        'b2_bucket' => '',
        'b2_path' => 'Geckada Backups',
        'b2_access_key' => '',
        'b2_secret_key' => '',
        's3_endpoint' => '',
        's3_region' => 'us-east-1',
        's3_bucket' => '',
        's3_path' => 'Geckada Backups',
        's3_access_key' => '',
        's3_secret_key' => '',
    ]);
    $settings['retention'] = max(1, min(30, (int) $settings['retention']));

    if (!empty($GLOBALS['mozzy_restore_provider'])) {
        $sources=(array)get_option('mozzy_assistance_restore_sources',[]);
        $source=$sources[$GLOBALS['mozzy_restore_provider']]??[];
        if ($GLOBALS['mozzy_restore_provider'] === 'google_drive') {
            // Recovery must never borrow a destination grant or its cached access token.
            foreach (array_keys($settings) as $key) if (strpos($key,'google_')===0) $settings[$key]='';
            if (($source['google_source_version'] ?? '') === '3') $settings=array_merge($settings,$source);
        } else $settings=array_merge($settings,$source);
    }
    return $settings;
}

function mozzy_assistance_backup_scope_for_preset($preset)
{
    if ($preset === 'essential') {
        return [
            'database' => 'yes',
            'uploads' => 'yes',
            'plugins' => 'yes',
            'plugin_scope' => 'all',
            'themes' => 'yes',
            'theme_scope' => 'all',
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

function mozzy_assistance_backup_child_choices()
{
    if (! function_exists('get_plugins')) {
        require_once ABSPATH.'wp-admin/includes/plugin.php';
    }
    $plugins = [];
    foreach (get_plugins() as $file => $plugin) {
        $key = dirname($file) === '.' ? $file : dirname($file);
        $plugins[$key] = $plugin['Name'];
    }
    $themes = [];
    foreach (wp_get_themes() as $key => $theme) {
        $themes[$key] = $theme->get('Name');
    }
    return [
        'database' => ['content' => 'Posts, pages & related content', 'comments' => 'Comments', 'users' => 'Users & profiles', 'settings' => 'Site settings', 'plugin_data' => 'Plugin tables & other data'],
        'uploads' => ['images' => 'Images', 'videos' => 'Videos', 'audio' => 'Audio', 'documents' => 'Documents', 'other' => 'Other uploaded files'],
        'plugins' => $plugins,
        'themes' => $themes,
        'wordpress_core' => ['admin' => 'Administration files (wp-admin)', 'includes' => 'WordPress libraries (wp-includes)', 'root' => 'Root files'],
        'other_content' => ['mu_plugins' => 'Must-use plugins', 'languages' => 'Languages', 'other' => 'Other wp-content files'],
    ];
}

function mozzy_assistance_backup_render_children($category, $choices, $selected, $custom)
{
    ?>
    <div class="mozzy-assistance-backup-children" data-backup-children="<?php echo esc_attr($category); ?>" <?php echo $custom ? '' : 'hidden'; ?>>
        <?php foreach ($choices as $value => $label) {
            $active = true;
            if ($category === 'plugins') {
                $active_plugins = (array) get_option('active_plugins', []);
                if (is_multisite()) { $active_plugins = array_merge($active_plugins, array_keys((array) get_site_option('active_sitewide_plugins', []))); }
                $roots = array_map(function ($file) { return dirname($file) === '.' ? $file : dirname($file); }, $active_plugins);
                $active = in_array($value, $roots, true);
            } elseif ($category === 'themes') {
                $active = in_array($value, [get_stylesheet(), get_template()], true);
            }
            ?>
        <label><input data-backup-active="<?php echo $active ? 'yes' : 'no'; ?>" type="checkbox" name="backup_children[<?php echo esc_attr($category); ?>][]" value="<?php echo esc_attr($value); ?>" <?php checked(in_array($value, $selected, true)); ?> data-backup-child="<?php echo esc_attr($category); ?>"> <span><?php echo esc_html($label); ?></span></label>
        <?php } ?>
        <?php if ($choices === []) { ?><small>No items available.</small><?php } ?>
    </div>
    <?php
}

/** Only relative folder/file paths within the displayed categories may be excluded. */
function mozzy_assistance_backup_normalize_exclusions($values)
{
    $result = [];
    foreach (['uploads', 'plugins', 'themes', 'other_content'] as $category) {
        foreach ((array) (is_array($values) ? ($values[$category] ?? []) : []) as $name) {
            if (! is_string($name)) { continue; }
            $name = rtrim($name, '/');
            if ($name === '' || $name[0] === '/' || preg_match('/[\\\\\x00-\x1f]/', $name)) { continue; }
            $segments = explode('/', $name);
            if (array_intersect($segments, ['', '.', '..'])) { continue; }
            $result[$category][] = $name;
        }
        if (isset($result[$category])) { $result[$category] = array_values(array_unique($result[$category])); }
    }
    return $result;
}

function mozzy_assistance_backup_normalize_scope($values)
{
    $exclusions = mozzy_assistance_backup_normalize_exclusions($values['excluded_entries'] ?? []);
    $preset = in_array($values['backup_preset'] ?? '', ['full', 'essential', 'custom'], true) ? $values['backup_preset'] : 'full';
    if ($preset !== 'custom') {
        return array_merge(['backup_preset' => $preset], mozzy_assistance_backup_scope_for_preset($preset), ['files' => 'yes', 'children' => null, 'excluded_entries' => $exclusions]);
    }
    $scope = [
        'backup_preset' => 'custom',
        'excluded_entries' => $exclusions,
        'database' => ($values['database'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'uploads' => ($values['uploads'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'plugins' => ($values['plugins'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'plugin_scope' => ($values['plugin_scope'] ?? '') === 'active' ? 'active' : 'all',
        'themes' => ($values['themes'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'theme_scope' => ($values['theme_scope'] ?? '') === 'active' ? 'active' : 'all',
        'wordpress_core' => ($values['wordpress_core'] ?? 'no') === 'yes' ? 'yes' : 'no',
        'other_content' => ($values['other_content'] ?? 'no') === 'yes' ? 'yes' : 'no',
    ];
    $scope['children'] = [];
    $submitted = isset($values['children']) && is_array($values['children']) ? $values['children'] : null;
    foreach (mozzy_assistance_backup_child_choices() as $category => $choices) {
        $selected = $submitted === null ? array_keys($choices) : (array) ($submitted[$category] ?? []);
        $scope['children'][$category] = array_values(array_intersect(array_keys($choices), array_filter($selected, 'is_string')));
        if ($scope[$category] !== 'yes') {
            $scope['children'][$category] = [];
        }
        if ($scope['children'][$category] === []) {
            $scope[$category] = 'no';
        }
    }
    $scope['files'] = in_array('yes', [$scope['uploads'], $scope['plugins'], $scope['themes'], $scope['wordpress_core'], $scope['other_content']], true) ? 'yes' : 'no';

    return $scope;
}

function mozzy_assistance_backup_update_settings($values)
{
    if (!empty($GLOBALS['mozzy_restore_provider']) && ($GLOBALS['mozzy_restore_provider'] !== 'google_drive' || (mozzy_assistance_backup_settings()['google_source_version'] ?? '') === '3')) { mozzy_assistance_restore_source_save($GLOBALS['mozzy_restore_provider'],$values); return; }
    if (array_key_exists('google_folder_id', $values) || array_key_exists('google_folder_name', $values)) delete_transient('mozzy_cloud_source_reported');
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

    if (mozzy_assistance_backup_decrypt($settings['google_managed_grant']) !== '') {
        return mozzy_assistance_google_managed_access_token();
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
        $folder_name = 'Geckada Backups';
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
            'connected' => mozzy_assistance_google_connected(),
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

function mozzy_assistance_backup_default_control($provider, $available, $compact = false)
{
    $default = mozzy_assistance_backup_settings()['default_destination'];
    if ($compact) {
        if (!$available) return;
        ?><button class="mozzy-destination-default" type="submit" form="mozzy-default-<?php echo esc_attr($provider); ?>" role="switch" aria-checked="<?php echo $default === $provider ? 'true' : 'false'; ?>" aria-label="Use Google Drive as the default backup destination"><span aria-hidden="true"></span>Default</button><?php
        return;
    }
    if ($default === $provider) {
        echo '<p><strong>Default destination</strong></p>';
        return;
    }
    if (! $available) {
        return;
    }
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="mozzy_assistance_backup_default_destination">
        <input type="hidden" name="backup_destination" value="<?php echo esc_attr($provider); ?>">
        <?php wp_nonce_field('mozzy_assistance_backup_default_destination'); ?>
        <p><button class="button button-secondary" type="submit">Set as default</button></p>
    </form>
    <?php
}

add_action('admin_post_mozzy_assistance_backup_default_destination', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to configure backup destinations.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_backup_default_destination');
    $destination = sanitize_key(wp_unslash($_POST['backup_destination'] ?? ''));
    $providers = (array) mozzy_assistance_backup_providers();
    if ($destination !== 'local' && empty($providers[$destination]['connected'])) {
        mozzy_assistance_set_notice('error', 'Connect this destination before setting it as default.');
        mozzy_assistance_backup_redirect();
        return;
    }
    $disable = ($_POST['default_enabled'] ?? '') === 'no';
    if (!$disable || mozzy_assistance_backup_settings()['default_destination'] === $destination) {
        mozzy_assistance_backup_update_settings(['default_destination' => $disable ? '' : $destination]);
    }
    mozzy_assistance_set_notice('success', $disable ? 'Default destination cleared. Future backups use all connected destinations.' : 'Default destination saved. Future backups will use this destination. A local recovery copy is always retained.');
    if (isset($_POST['default_enabled'])) {
        wp_safe_redirect(admin_url('admin.php?page=geckada-backups#mozzy-google-drive'));
        exit;
    }
    mozzy_assistance_backup_redirect();
});

function mozzy_assistance_backup_upload_destinations($path, $context = [])
{
    $results = [];
    $errors = [];
    // Restore consent explicitly selects a verified local safety snapshot, independent of remote accounts.
    if (($context['purpose'] ?? '') === 'pre_restore' && ($context['recovery_local_safety'] ?? '') === 'yes') return ['results'=>[], 'errors'=>[]];

    // Safety backups must reach every connected destination before updates start.
    $protected = ($context['purpose'] ?? '') === 'protected_update';
    $default = $protected ? '' : mozzy_assistance_backup_settings()['default_destination'];
    $providers = (array) mozzy_assistance_backup_providers();
    if ($default === 'local') {
        return ['results' => [], 'errors' => []];
    }
    if ($default !== '' && empty($providers[$default]['connected'])) {
        return ['results' => [], 'errors' => [$default => 'The default backup destination is disconnected. Reconnect it or choose another default destination.']];
    }
    foreach ($providers as $key => $provider) {
        if (in_array($key, $context['skip_destinations'] ?? [], true)) { continue; }
        if ($default !== '' && $key !== $default) {
            continue;
        }
        if (empty($provider['connected'])) {
            continue;
        }
        if (empty($provider['upload_callback']) || ! is_callable($provider['upload_callback'])) {
            $errors[$key] = 'The connected backup destination cannot upload files.';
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
    $files = mozzy_assistance_set_google_files($token, $settings['google_folder_id']);
    if (is_wp_error($files)) { return; }
    $site_hash = hash('sha256', strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST)));
    $site_prefix = 'mozzy-'.sanitize_title((string) wp_parse_url(home_url('/'), PHP_URL_HOST)).'-';
    $site_files = array_values(array_filter($files, function ($file) use ($site_hash, $site_prefix) {
        if (! mozzy_assistance_set_safe_name($file['name'] ?? '')) { return false; }
        $properties = isset($file['appProperties']) && is_array($file['appProperties']) ? $file['appProperties'] : [];
        if (! empty($properties['mozzySiteHash'])) {
            return hash_equals($site_hash, (string) $properties['mozzySiteHash']);
        }

        return strpos((string) ($file['name'] ?? ''), $site_prefix) === 0;
    }));
    foreach ($site_files as &$file) { $file['created_at'] = strtotime($file['createdTime'] ?? '') ?: 0; }
    unset($file);
    foreach (mozzy_assistance_set_expired_files($site_files, $retention) as $file) {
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
            array_filter(glob($storage_directory.'/*.zip') ?: [], function ($path) { return mozzy_assistance_set_safe_name(basename($path)); }) ?: [],
            array_filter(glob($storage_directory.'/*.mzb') ?: [], function ($path) { return mozzy_assistance_set_safe_name(basename($path)); }) ?: []
        );
    }
    $request = get_option('mozzy_assistance_restore_request', []);
    $pinned = ! empty($request['source_filename']) ? mozzy_assistance_set_group($request['source_filename']) : '';
    $files = array_map(function ($path) { return ['name' => basename($path), 'path' => $path, 'created_at' => filemtime($path)]; }, $local);
    foreach (mozzy_assistance_set_expired_files($files, $retention, $pinned) as $file) { wp_delete_file($file['path']); }

    $providers = (array) mozzy_assistance_backup_providers();
    foreach ((array) $successful_providers as $key) {
        if (! empty($providers[$key]['cleanup_callback']) && is_callable($providers[$key]['cleanup_callback'])) {
            call_user_func($providers[$key]['cleanup_callback']);
        }
    }
}

require_once __DIR__.'/encryption.php';
require_once __DIR__.'/background.php';
require_once __DIR__.'/multipart.php';
require_once __DIR__.'/restore.php';
require_once __DIR__.'/import.php';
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
        mozzy_assistance_set_notice('success', 'Backup encryption setting saved for local and off-site copies. The schedule remains managed in Geckada.');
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
        'excluded_entries' => isset($_POST['backup_excluded_entries']) && is_string($_POST['backup_excluded_entries']) ? json_decode(wp_unslash($_POST['backup_excluded_entries']), true) : ($old['excluded_entries'] ?? []),
        'children' => isset($_POST['backup_children_present']) ? map_deep((array) wp_unslash($_POST['backup_children'] ?? []), 'sanitize_text_field') : null,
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
        'retention' => max(1, min(30, absint($_POST['backup_retention'] ?? $old['retention']))),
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
    $folder_name = isset($_POST['google_folder_name']) ? sanitize_text_field(wp_unslash($_POST['google_folder_name'])) : 'Geckada Backups';
    $folder_name = $folder_name !== '' ? $folder_name : 'Geckada Backups';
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
        'google_folder_name' => ! empty($old['google_managed_grant']) ? $old['google_folder_name'] : $folder_name,
        'google_folder_id' => ! empty($old['google_managed_grant']) || $folder_name === $old['google_folder_name'] ? $old['google_folder_id'] : '',
    ]);
    mozzy_assistance_set_notice('success', 'Advanced Google Drive settings saved. Connect using your own application to apply them.');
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
        $prefix.'path' => trim(sanitize_text_field(wp_unslash($_POST['storage_path'] ?? 'Geckada Backups')), '/ '),
        $prefix.'access_key' => sanitize_text_field(wp_unslash($_POST['storage_access_key'] ?? '')),
        $prefix.'secret_key' => $secret,
    ]);
    mozzy_assistance_set_notice('success', ($provider === 'backblaze_b2' ? 'Backblaze B2' : 'S3-compatible storage').' settings saved. Set this destination as default to use it for future backups.');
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
        $prefix.'path' => 'Geckada Backups',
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
        mozzy_assistance_backup_request_cancel();
        mozzy_assistance_set_notice('success', mozzy_assistance_backup_job() ? 'Cancellation requested. Waiting for the current operation to finish safely.' : 'The backup has stopped. Check its final status above.');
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
    foreach ($history as $item) { foreach (($item['parts'] ?? []) as $part) { $allowed[] = $part['filename']; } }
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
    $restore_source=!empty($_REQUEST['source']);
    if (!mozzy_assistance_access_allowed($restore_source ? 'restore' : 'owner')) wp_die('You do not have access to this Google connection.');
    if ($restore_source) $GLOBALS['mozzy_restore_provider']='google_drive';
    $settings = mozzy_assistance_backup_settings();
    if($restore_source&&($settings['google_source_version']??'')!=='2')mozzy_assistance_restore_popup_complete('Save the recovery OAuth settings before signing in.');
    if ($settings['google_client_id'] === '' || mozzy_assistance_backup_decrypt($settings['google_client_secret']) === '') {
        mozzy_assistance_set_notice('error', 'Save a Google OAuth client ID and secret before connecting Drive.');
        mozzy_assistance_backup_redirect();
    }
    try {
        $state = mozzy_assistance_base64url(random_bytes(32));
        $verifier = mozzy_assistance_base64url(random_bytes(48));
    } catch (Exception $exception) {
        mozzy_assistance_set_notice('error', 'WordPress could not start secure Google authorization.');
        mozzy_assistance_backup_redirect();
    }
    $redirect_uri = admin_url('admin-post.php?action=geckada_google_callback');
    set_transient('mozzy_assistance_google_'.$state, ['redirect_uri'=>$redirect_uri, 'user_id'=>get_current_user_id(), 'return_page'=>($_REQUEST['return_page'] ?? '') === 'restore' ? 'restore' : 'backups', 'source'=>$restore_source, 'verifier'=>$verifier, 'client_fingerprint'=>hash('sha256',$settings['google_client_id'].'|'.$settings['google_client_secret']), 'popup'=>!empty($_REQUEST['popup'])], 10 * MINUTE_IN_SECONDS);
    wp_safe_redirect(add_query_arg([
        'client_id' => $settings['google_client_id'],
        'code_challenge'=>mozzy_assistance_base64url(hash('sha256',$verifier,true)), 'code_challenge_method'=>'S256',
        'redirect_uri' => $redirect_uri,
        'response_type' => 'code',
        'scope' => $restore_source ? 'https://www.googleapis.com/auth/drive.readonly' : 'https://www.googleapis.com/auth/drive.file',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'include_granted_scopes' => 'true',
        'state' => $state,
    ], 'https://accounts.google.com/o/oauth2/v2/auth'));
    exit;
});

// Google OAuth uses an expiring, single-use random state tied to the current administrator.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
$mozzy_google_oauth_callback = function () {
    if (! current_user_can('manage_options') || (!mozzy_assistance_access_allowed('owner') && !mozzy_assistance_access_allowed('restore'))) {
        wp_die(esc_html__('You are not allowed to connect Google Drive.', 'mozzy-assistance'));
    }
    $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
    $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
    $user_id = $state !== '' ? get_transient('mozzy_assistance_google_'.$state) : false;
    $oauth_redirect_uri = is_array($user_id) ? ($user_id['redirect_uri'] ?? admin_url('admin-post.php?action=mozzy_assistance_google_callback')) : admin_url('admin-post.php?action=mozzy_assistance_google_callback');
    $return_page = is_array($user_id) ? ($user_id['return_page'] ?? 'backups') : 'backups';
    $popup=is_array($user_id)&&!empty($user_id['popup']);
    $restore_source=is_array($user_id)&&!empty($user_id['source']);
    $verifier=is_array($user_id)?($user_id['verifier']??''):'';
    $client_fingerprint=is_array($user_id)?($user_id['client_fingerprint']??''):'';
    $user_id = is_array($user_id) ? ($user_id['user_id'] ?? 0) : $user_id;
    if ($restore_source) $GLOBALS['mozzy_restore_provider']='google_drive';
    if (!mozzy_assistance_access_allowed($restore_source ? 'restore' : 'owner')) wp_die('You do not have access to this Google connection.');
    if ((int) $user_id !== get_current_user_id() || $code === '') {
        if($popup&&$restore_source&&(int)$user_id===get_current_user_id()){delete_transient('mozzy_assistance_google_'.$state);mozzy_assistance_restore_popup_complete('Google sign-in was cancelled.');}
        mozzy_assistance_set_notice('error', 'Google Drive authorization expired or was cancelled.');
        mozzy_assistance_backup_redirect();
    }
    delete_transient('mozzy_assistance_google_'.$state);
    $settings = mozzy_assistance_backup_settings();
    if ($restore_source && !hash_equals($client_fingerprint,hash('sha256',$settings['google_client_id'].'|'.$settings['google_client_secret']))) mozzy_assistance_restore_popup_complete('Google setup changed. Start sign-in again.');
    $response = wp_remote_post('https://oauth2.googleapis.com/token', [
        'timeout' => 30,
        'body' => [
            'code' => $code,
            'client_id' => $settings['google_client_id'],
            'client_secret' => mozzy_assistance_backup_decrypt($settings['google_client_secret']),
            'redirect_uri' => $oauth_redirect_uri,
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ],
    ]);
    $payload = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200 || empty($payload['refresh_token']) || empty($payload['access_token']) || ($restore_source && !in_array('https://www.googleapis.com/auth/drive.readonly',explode(' ',$payload['scope']??''),true))) {
        if($popup&&$restore_source)mozzy_assistance_restore_popup_complete('Google Drive recovery access was not granted. Sign in again and allow read access.');
        mozzy_assistance_set_notice('error', 'Google Drive did not return durable backup access. Try connecting again.');
        mozzy_assistance_backup_redirect();
    }
    $refresh = mozzy_assistance_backup_encrypt($payload['refresh_token']);
    $access = mozzy_assistance_backup_encrypt($payload['access_token']);
    if (is_wp_error($refresh) || is_wp_error($access)) {
        if($popup&&$restore_source)mozzy_assistance_restore_popup_complete('This server could not encrypt the Google recovery credentials.');
        mozzy_assistance_set_notice('error', 'Google credentials could not be encrypted on this server.');
        mozzy_assistance_backup_redirect();
    }
    mozzy_assistance_backup_update_settings([
        'google_managed_grant' => '',
        'google_refresh_token' => $refresh,
        'google_access_token' => $access,
        'google_token_expires' => time() + max(300, (int) ($payload['expires_in'] ?? 3600)),
    ]);
    if ($popup && $restore_source) mozzy_assistance_restore_popup_complete();
    mozzy_assistance_set_notice('success', $restore_source ? 'Google Drive recovery source connected.' : 'Google Drive connected with file-only access.');
    if ($return_page === 'restore') { wp_safe_redirect(admin_url('admin.php?page=geckada-restore')); exit; }
    mozzy_assistance_backup_redirect();
};
add_action('admin_post_geckada_google_callback', $mozzy_google_oauth_callback);
add_action('admin_post_mozzy_assistance_google_callback', $mozzy_google_oauth_callback);
unset($mozzy_google_oauth_callback);
// phpcs:enable WordPress.Security.NonceVerification.Recommended

add_action('admin_post_mozzy_assistance_google_disconnect', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to disconnect Google Drive.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_google_disconnect');
    $settings = mozzy_assistance_backup_settings();
    $grant = mozzy_assistance_backup_decrypt($settings['google_managed_grant']);
    if ($grant !== '') {
        $result = mozzy_assistance_google_managed_request('disconnect', ['grant' => $grant]);
        if (is_wp_error($result)) {
            mozzy_assistance_set_notice('error', 'Geckada could not disconnect Google Drive. Try again when the connection is available.');
            mozzy_assistance_backup_redirect();
        }
    }
    $token = mozzy_assistance_backup_decrypt($settings['google_refresh_token']);
    if ($token !== '') {
        wp_remote_post('https://oauth2.googleapis.com/revoke', ['timeout' => 15, 'body' => ['token' => $token]]);
    }
    mozzy_assistance_backup_update_settings([
        'google_managed_grant' => '',
        'google_refresh_token' => '',
        'google_access_token' => '',
        'google_token_expires' => 0,
        'google_folder_id' => '',
    ]);
    mozzy_assistance_set_notice('success', 'Google Drive authorization removed. Existing Drive backups were not deleted.');
    mozzy_assistance_backup_redirect();
});

/** Native export entry points; no export runs while listing applications. */
function mozzy_assistance_backup_applications()
{
    $template = strtolower((string) wp_get_theme()->get_template());
    return [
        ['name' => 'Elementor', 'group' => 'Page builders', 'active' => defined('ELEMENTOR_VERSION'), 'icon' => 'elementor.svg', 'text' => 'Site templates and saved designs.', 'url' => admin_url('edit.php?post_type=elementor_library'), 'action' => 'Open templates'],
        ['name' => 'Divi', 'group' => 'Page builders', 'active' => $template === 'divi' || defined('ET_BUILDER_PLUGIN_VERSION'), 'icon' => 'divi.png', 'text' => 'Saved layouts and library collections.', 'url' => admin_url('edit.php?post_type=et_pb_layout'), 'action' => 'Open layout library'],
        ['name' => 'Avada', 'group' => 'Page builders', 'active' => $template === 'avada' || defined('FUSION_BUILDER_VERSION'), 'icon' => 'avada.svg', 'text' => 'Builder content and settings.', 'url' => 'https://avada.com/documentation/how-to-use-the-avada-builder-options/', 'action' => 'Export guide'],
        ['name' => 'WooCommerce', 'group' => 'Other exports', 'active' => defined('WC_VERSION'), 'icon' => 'woocommerce.png', 'text' => 'Product CSV. Does not include orders.', 'url' => admin_url('edit.php?post_type=product&page=product_exporter'), 'action' => 'Open product export'],
        ['name' => 'WPForms', 'group' => 'Other exports', 'active' => defined('WPFORMS_VERSION'), 'icon' => 'wpforms.png', 'text' => 'Form definitions. Does not include entries.', 'url' => admin_url('admin.php?page=wpforms-tools&view=export'), 'action' => 'Open form export'],
        ['name' => 'The Events Calendar', 'group' => 'Other exports', 'active' => class_exists('Tribe__Events__Main'), 'icon' => 'events-calendar.gif', 'text' => 'Calendar events in iCalendar format.', 'url' => function_exists('tribe_get_events_link') ? tribe_get_events_link() : '', 'action' => 'Open calendar'],
    ];
}

function mozzy_assistance_backup_applications_render()
{
    $preview = defined('MOZZY_APPLICATION_EXPORT_PREVIEW') && MOZZY_APPLICATION_EXPORT_PREVIEW
        && wp_parse_url(home_url('/'), PHP_URL_HOST) === 'wordpress-demo.test';
    $apps = array_filter(mozzy_assistance_backup_applications(), function ($app) use ($preview) { return $preview || $app['active']; });
    if (! $apps) return;
    ?>
    <details class="mozzy-assistance-destination mozzy-application-exports" <?php echo $preview ? 'open' : ''; ?>>
        <summary><span class="mozzy-assistance-provider-icon mozzy-accordion-symbol" aria-hidden="true"><svg viewBox="0 0 26 26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="15" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="15" width="7" height="7" rx="1.5"/><path d="M15 18h7m-3-3 3 3-3 3"/></svg></span><strong class="mozzy-assistance-provider-name">Application backups &amp; exports</strong></summary>
        <div class="mozzy-assistance-destination-body">
            <?php if ($preview) { ?><p class="mozzy-integration-preview-note">Integration preview · Six sample cards. Export actions are disabled.</p><?php } ?>
            <?php foreach (['Page builders', 'Other exports'] as $group) {
                $items = array_filter($apps, function ($app) use ($group) { return $app['group'] === $group; });
                if (! $items) continue;
            ?>
            <h4 class="mozzy-integration-group-title"><?php echo esc_html($group); ?></h4>
            <div class="mozzy-integration-grid">
                <?php foreach ($items as $app) { ?>
                <div class="mozzy-application-card">
                    <div class="mozzy-integration-heading">
                        <?php if ($app['icon']) { ?><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/integration-'.$app['icon']); ?>" alt="" width="36" height="36"><?php } ?>
                        <h4><?php echo esc_html($app['name']); ?></h4><span class="mozzy-integration-badge"><?php echo $preview ? 'Demo' : 'Detected'; ?></span>
                    </div>
                    <p><?php echo esc_html($app['text']); ?></p>
                    <?php if ($preview) { ?><button type="button" class="button button-secondary" disabled><?php echo esc_html($app['action']); ?></button>
                    <?php } elseif ($app['url']) { ?><a class="button button-secondary" href="<?php echo esc_url($app['url']); ?>"><?php echo esc_html($app['action']); ?></a><?php } ?>
                </div>
                <?php } ?>
            </div>
            <?php } ?>
            <p class="mozzy-assistance-help">Exports download separately from Geckada backups.</p>
        </div>
    </details>
    <?php
}

function mozzy_assistance_backup_render()
{
    $settings = mozzy_assistance_backup_settings();
    $scope = mozzy_assistance_backup_normalize_scope($settings);
    $child_choices = mozzy_assistance_backup_child_choices();
    $custom = $scope['backup_preset'] === 'custom';
    $status = (array) get_option('mozzy_assistance_backup_status', []);
    $connected = mozzy_assistance_google_connected();
    $managed_policy = mozzy_assistance_backup_managed_policy();
    $next = wp_next_scheduled($managed_policy ? 'mozzy_assistance_managed_backup' : 'mozzy_assistance_backup');
    $redirect_uri = admin_url('admin-post.php?action=geckada_google_callback');
    // The option stores at most 20 records. Show every record so deleting one
    // cannot make a similar-looking older record silently take its place.
    $history = (array) get_option('mozzy_assistance_backup_history', []);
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
    <?php ob_start(); ?>
        <div class="mozzy-assistance-backup-actions mozzy-top-backup-actions" data-mozzy-backup-actions>
            <?php if (! $managed_policy || $running) { ?><form class="mozzy-backup-start" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_backup_now"><?php wp_nonce_field('mozzy_assistance_backup_now'); ?><?php if (mozzy_assistance_access_allowed('owner') && ! $running && in_array($status['state'] ?? '', ['success', 'warning', 'error'], true)) { ?><button type="button" class="mozzy-backup-indicator" data-guided-restore-result="<?php echo esc_attr(hash('sha256', wp_json_encode([get_current_user_id(), $status['job_id'] ?? '', $status['updated_at'] ?? 0, $status['state'] ?? '', get_option('mozzy_assistance_restore_status', [])]))); ?>" data-guided-restore-open data-action-tooltip="Guided restore" aria-label="Guided restore" aria-haspopup="dialog" aria-controls="mozzy-guided-restore-status"><span class="mozzy-backup-heartbeat" aria-hidden="true"></span></button><?php } ?><button class="button button-primary" type="submit" data-mozzy-backup-now <?php disabled($running || $restore_active || $protected_update_active || $recovery_active); ?>><?php echo $running ? 'Backup running' : 'Back up now'; ?></button></form><?php } ?>
            <?php if ($running) { ?>
                <form data-progress-cancel method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_backup_job_action"><input type="hidden" name="backup_job_action" value="cancel"><?php wp_nonce_field('mozzy_assistance_backup_job_action'); ?><button class="button button-secondary" type="submit">Cancel backup</button></form>
            <?php } ?>
        </div>
    <?php $top_backup_actions = ob_get_clean(); ?>
    <section class="mozzy-assistance-backup" aria-label="Backup settings">
        <div data-backup-history-slot>
        <?php
        $diagnostic = get_option('mozzy_assistance_backup_diagnostics', []);
        if (! empty($diagnostic['job_id'])) {
            $events = $diagnostic['events'] ?? [];
            $last_event = $events ? end($events) : [];
            $result_labels = ['success' => 'Completed', 'warning' => 'Needs attention', 'error' => 'Failed', 'cancelled' => 'Cancelled'];
            $diagnostic_result = $result_labels[$last_event['event'] ?? ''] ?? (($job['id'] ?? '') === $diagnostic['job_id'] ? 'In progress' : 'Last recorded backup');
            ?>
            <div class="mozzy-backup-diagnostic-notice" data-backup-diagnostic data-diagnostic-content <?php echo get_user_meta(get_current_user_id(), 'mozzy_show_backup_diagnostics', true) === 'yes' ? '' : 'hidden'; ?>>
                <button type="button" class="mozzy-backup-diagnostic-close" data-diagnostic-close aria-label="Dismiss backup diagnostics">×</button>
                <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=mozzy_assistance_backup_diagnostics'), 'mozzy_assistance_backup_diagnostics')); ?>">Download backup diagnostics</a>
                <p><strong><?php echo esc_html($diagnostic_result); ?></strong> · Backup started <?php echo esc_html(wp_date('j M Y, g:i:s a T', (int) $diagnostic['started_at'])); ?><br>
                Report updated <?php echo esc_html(wp_date('j M Y, g:i:s a T', (int) ($last_event['at'] ?? $diagnostic['started_at']))); ?> · v<?php echo esc_html($diagnostic['connector_version'] ?? ''); ?></p>
                <p class="mozzy-assistance-help">Downloads the latest saved report at the time you click. It does not start a backup or run a new check.</p>
            </div>
        <?php } ?>
        <?php if (! $running && in_array($status['state'] ?? '', ['error', 'warning'], true)) { ?>
            <div class="mozzy-assistance-notice is-error" role="alert" data-backup-result-warning><button type="button" class="mozzy-backup-warning-close" data-backup-warning-close aria-label="Dismiss backup warning"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button><strong><?php echo ($status['state'] ?? '') === 'error' ? 'Backup failed' : 'Backup needs attention'; ?></strong><p><?php echo esc_html($status['message'] ?? 'Check the backup destination and try again.'); ?></p></div>
        <?php } ?>
        <?php if (!$history) { ?><div class="mozzy-backup-history-heading"><?php echo $top_backup_actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div><?php } ?>
        <?php if ($history) { ?>
            <section class="mozzy-assistance-backup-history" data-backup-history aria-labelledby="mozzy-backup-history-title">
            <div class="mozzy-backup-history-heading"><h3 id="mozzy-backup-history-title">Recent backups</h3><?php echo $top_backup_actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </div>
            <p class="mozzy-backup-history-explainer">Showing all <?php echo esc_html(count($history)); ?> backup records. Deleting a row removes that record from this list.</p>
            <div class="mozzy-backup-history-scroll">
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
                <tr class="mozzy-backup-entry" data-backup-file="<?php echo esc_attr($filename); ?>"><td data-label="Created"><?php echo esc_html(wp_date('j M Y, g:i a', (int) ($item['created_at'] ?? 0))); ?><?php if (isset($item['duration_seconds'])) { $duration = max(0, (int) $item['duration_seconds']); $duration_label = ($duration >= 3600 ? intdiv($duration, 3600).'h ' : '').($duration >= 60 ? intdiv($duration % 3600, 60).'m ' : '').($duration % 60).'s'; ?><small class="mozzy-backup-duration">Completed in <?php echo esc_html($duration_label); ?></small><?php } ?></td><td data-label="Size"><?php echo esc_html(size_format((int) ($item['bytes'] ?? 0), 1)); ?></td><td data-label="Destination"><?php echo esc_html($destination_text); ?></td><td class="mozzy-assistance-history-actions"><span class="mozzy-history-action-group"><?php if ($local_available) { ?><?php if (! empty($item['parts'])) { ?><button type="button" class="button button-small" data-backup-download-row data-core-logo="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/wordpress-core-logo.png'); ?>" data-file="<?php echo esc_attr($filename); ?>" data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_assistance_prepare_downloads')); ?>" aria-expanded="false" aria-label="Download backup set" data-action-tooltip="Download backup set"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/></svg><span class="screen-reader-text">Download backup</span></button><?php } else { ?><a aria-label="Download" data-action-tooltip="Download" class="button button-small" href="<?php echo esc_url($download); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/></svg><span class="screen-reader-text">Download</span></a><?php } ?><?php if (mozzy_assistance_access_allowed('owner') && ! $restore_active && ! $protected_update_active && ! $recovery_active) { ?> <button aria-label="Restore" data-action-tooltip="Restore" class="button button-small mozzy-action-neutral" type="button" data-open-dialog="<?php echo esc_attr($restore_dialog); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9a8 8 0 1 1 0 6M4 3v6h6"/></svg><span class="screen-reader-text">Restore</span></button><?php } ?><?php } else { ?><span class="mozzy-backup-unavailable" tabindex="0" data-action-tooltip="The local backup file is unavailable, so it cannot be downloaded or restored here. It may have been removed by retention cleanup or deleted elsewhere. Cloud copies may still exist.">Local file unavailable</span><?php } ?> <?php if (mozzy_assistance_access_allowed('owner')) { ?><button aria-label="Delete" data-action-tooltip="Delete" class="button button-small mozzy-action-disconnect" type="button" data-backup-delete-open="mozzy-delete-<?php echo esc_attr(substr(sha1($filename), 0, 12)); ?>" <?php disabled($running || $restore_active || $protected_update_active || $recovery_active); ?>><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/></svg><span class="screen-reader-text">Delete</span></button><?php } ?></span></td></tr>
            <?php } ?>
            </tbody></table>
            </div>

            </section>
        <?php } ?>
        </div>
        <?php if (mozzy_assistance_access_allowed('owner')) { ?>
        <?php if ($managed_policy) { ?>
            <div class="mozzy-assistance-backup-status">
                <strong>Managed by Geckada</strong><br>
                <?php echo ! empty($managed_policy['enabled']) ? 'Scheduled backups are controlled from the Geckada project.' : 'Scheduled backups are paused in Geckada.'; ?>
                <br><small><?php echo esc_html(ucfirst($managed_policy['frequency'] ?? 'scheduled')); ?> · <?php echo esc_html(ucfirst($managed_policy['preset'] ?? 'full')); ?> site · retain <?php echo esc_html((int) ($managed_policy['retention'] ?? 4)); ?> copies</small>
                <?php if ($next) { ?><br><small>Next managed run: <?php echo esc_html(wp_date('j M Y, g:i a', $next)); ?></small><?php } ?>
            </div>
            <p class="mozzy-assistance-help">Destination credentials, recovery keys and restore controls remain on this WordPress website. Change the schedule or request a backup from Geckada.</p>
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
                <fieldset class="mozzy-assistance-choice-field">
                    <legend>Schedule</legend>
                    <div class="mozzy-assistance-segments">
                        <?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly'] as $value => $label) { ?>
                        <label><input type="radio" name="backup_schedule" value="<?php echo esc_attr($value); ?>" <?php checked($settings['schedule'], $value); ?>><span><?php echo esc_html($label); ?></span></label>
                        <?php } ?>
                    </div>
                </fieldset>
                <fieldset class="mozzy-assistance-choice-field">
                    <legend>Copies to retain <span class="mozzy-retention-info"><button type="button" class="mozzy-retention-info-button" aria-label="About copies to retain" aria-describedby="mozzy-retention-help">i</button><span id="mozzy-retention-help" class="mozzy-assistance-help mozzy-assistance-retention-help" role="tooltip" hidden><?php echo (int) $settings['retention'] === 1 ? 'Keep the most recent backup. After a new backup completes successfully, the previous backup is removed.' : 'Keep the '.esc_html($settings['retention']).' most recent backups. After a new backup completes successfully, the oldest is removed if there are more than '.esc_html($settings['retention']).'.'; ?></span></span></legend>
                    <div class="mozzy-assistance-discs">
                    <?php $retention_choices = range(1, 5); if ($settings['retention'] > 5) { $retention_choices[] = $settings['retention']; } foreach ($retention_choices as $copies) { ?>
                        <label><input type="radio" name="backup_retention" aria-describedby="mozzy-retention-help" value="<?php echo esc_attr($copies); ?>" aria-label="<?php echo esc_attr($copies.' '.($copies === 1 ? 'copy' : 'copies')); ?>" <?php checked((int) $settings['retention'], $copies); ?>><span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="3"/><path d="M5 9a8 8 0 0 1 4-4M15 19a8 8 0 0 0 4-4"/></svg><strong><?php echo esc_html($copies); ?></strong></span></label>
                    <?php } ?>
                    </div>

                </fieldset>
            </div>
                    <fieldset class="mozzy-assistance-choice-field mozzy-assistance-backup-preset">
                        <legend>Backup preset</legend>
                        <div class="mozzy-backup-preset-row"><div class="mozzy-assistance-segments" data-mozzy-backup-preset>
                        <?php foreach (['full' => 'Full site', 'essential' => 'Essential files', 'custom' => 'Custom'] as $value => $label) { ?>
                            <label><input type="radio" name="backup_preset" value="<?php echo esc_attr($value); ?>" <?php checked($scope['backup_preset'], $value); ?>><span><?php echo esc_html($label); ?></span></label>
                        <?php } ?>
                        </div>
                        <div class="mozzy-backup-size" data-backup-size data-cached="<?php echo esc_attr(wp_json_encode(mozzy_assistance_backup_size_cached())); ?>" data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_assistance_backup_size')); ?>"><span data-backup-size-label>Estimated source size</span><strong data-backup-size-value tabindex="0" aria-describedby="mozzy-size-tooltip">Calculating…</strong><span id="mozzy-size-tooltip" role="tooltip" hidden>Estimated size of the selected files and database before compression. The final backup size may differ. Estimates refresh after 15 minutes; the last result stays visible while updating.</span></div></div>
                    </fieldset>
                    <input type="hidden" name="backup_children_present" value="1">
                    <input type="hidden" name="backup_excluded_entries" value="<?php echo esc_attr(wp_json_encode($scope['excluded_entries'] ?? [])); ?>">
                    <div class="mozzy-assistance-backup-components" data-mozzy-backup-components>
                        <?php foreach (['database' => 'Database', 'uploads' => 'Media uploads', 'plugins' => 'Plugins', 'themes' => 'Themes', 'wordpress_core' => 'WordPress core', 'other_content' => 'Other wp-content files'] as $category => $label) { ?>
                        <div class="mozzy-assistance-backup-component">
                            <label><input type="checkbox" name="backup_<?php echo esc_attr($category); ?>" value="1" <?php checked($scope[$category], 'yes'); ?> data-mozzy-backup-component <?php if (in_array($category, ['plugins', 'themes'], true)) { ?>data-mozzy-scope-toggle="<?php echo $category === 'plugins' ? 'plugin' : 'theme'; ?>"<?php } ?>> <strong><?php echo esc_html($label); ?></strong></label>
                            <?php if (in_array($category, ['plugins', 'themes'], true)) { $kind = $category === 'plugins' ? 'plugin' : 'theme'; ?>
                            <select name="backup_<?php echo esc_attr($kind); ?>_scope" aria-label="<?php echo esc_attr($label.' to back up'); ?>" data-mozzy-scope-select="<?php echo esc_attr($kind); ?>" <?php echo $custom ? 'hidden' : ''; ?>>
                                <option value="all" <?php selected($scope[$kind.'_scope'], 'all'); ?>>All installed <?php echo esc_html($category); ?></option>
                                <option value="active" <?php selected($scope[$kind.'_scope'], 'active'); ?>><?php echo $kind === 'plugin' ? 'Active plugins only' : 'Active theme and parent only'; ?></option>
                            </select>
                            <div class="mozzy-assistance-segments mozzy-component-scope" data-component-scope="<?php echo esc_attr($kind); ?>" role="group" aria-label="<?php echo esc_attr($label.' to back up'); ?>">
                                <?php foreach (['all' => ($kind === 'plugin' ? 'All plugins' : 'All themes'), 'active' => ($kind === 'plugin' ? 'Active plugins' : 'Active theme')] as $choice => $choice_label) { ?>
                                <label><input type="radio" name="mozzy_<?php echo esc_attr($kind); ?>_choice" value="<?php echo esc_attr($choice); ?>" <?php checked($scope[$kind.'_scope'], $choice); ?>><span><?php echo esc_html($choice_label); ?></span></label>
                                <?php } ?>
                            </div>
                            <?php } ?>
                            <?php mozzy_assistance_backup_render_children($category, $child_choices[$category], $custom ? ($scope['children'][$category] ?? []) : array_keys($child_choices[$category]), $custom); ?>
                            <?php if (in_array($category, ['uploads', 'plugins', 'themes', 'other_content'], true)) { ?>
                            <details class="mozzy-content-sizes" data-backup-folder-sizes="<?php echo esc_attr($category); ?>">
                                <summary>Folder and file sizes</summary>
                                <p class="mozzy-assistance-help">Sizes before compression, largest first. Folder sizes include their contents. Uncheck items to exclude them, then save settings. Backup exclusions apply.</p>
                                <p data-content-sizes-status>Calculating folder sizes…</p>
                                <dl data-content-sizes-list hidden></dl>
                            </details>
                            <?php } ?>
                        </div>
                        <?php } ?>
                    </div>
            <div class="mozzy-assistance-settings-save mozzy-backup-settings-actions">
                <div class="mozzy-backup-control-help"><label class="mozzy-backup-icon-choice" aria-describedby="mozzy-schedule-help"><input type="checkbox" name="backup_enabled" aria-describedby="mozzy-schedule-help" value="1" <?php checked($settings['enabled'], 'yes'); ?>><span><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 11h18m-14 5 3 3 6-6"/></svg>Run scheduled backups</span></label><span id="mozzy-schedule-help" class="mozzy-control-tooltip" role="tooltip" hidden>Turn this on and save your settings to back up your website automatically using your selected schedule. Saving does not start a backup straight away. Use Back up now if you want a backup now.</span></div>
                <div class="mozzy-backup-control-help"><label class="mozzy-backup-icon-choice" aria-describedby="mozzy-encryption-help"><input type="checkbox" name="backup_encryption" aria-describedby="mozzy-encryption-help" value="1" <?php checked($settings['encryption'], 'yes'); ?>><span><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/></svg>Encrypt new backups</span></label><span id="mozzy-encryption-help" class="mozzy-control-tooltip" role="tooltip" hidden>Protect new backup files with a recovery key so they cannot be opened without it. This protects both local backups and copies sent to cloud storage. Open this control to generate or import a recovery key, and keep the key file somewhere safe. You will need it to restore an encrypted backup if the key stored on this website is lost.</span></div>
                <button class="button button-secondary" type="submit">Save settings</button>
            </div>
        </form>
        <?php } ?>
        <?php mozzy_assistance_backup_applications_render(); ?>
        <details class="mozzy-backup-advanced mozzy-assistance-destination">
            <summary><span class="mozzy-assistance-provider-icon mozzy-accordion-symbol" aria-hidden="true"><svg viewBox="0 0 26 26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h4m4 0h10M4 13h10m4 0h4M4 20h4m4 0h10"/><circle cx="10" cy="6" r="2"/><circle cx="16" cy="13" r="2"/><circle cx="10" cy="20" r="2"/></svg></span><strong class="mozzy-assistance-provider-name">Advanced</strong></summary>
            <div class="mozzy-assistance-destination-body">
            <label class="mozzy-diagnostics-toggle"><input type="checkbox" role="switch" data-diagnostics-toggle data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_diagnostics_visibility')); ?>" <?php checked(get_user_meta(get_current_user_id(), 'mozzy_show_backup_diagnostics', true), 'yes'); ?>><span class="mozzy-diagnostics-switch" aria-hidden="true"></span><span>Show diagnostics</span></label>
            <p class="mozzy-assistance-help">Show the diagnostic download panel and processing details for your account. Reports are still recorded when this is off.</p>
            <p role="status" data-diagnostics-feedback></p>
            </div>
        </details>
        <h3 id="mozzy-backup-destinations" class="mozzy-assistance-destination-heading">Backup destinations</h3>
        <?php
        $default_destination = $settings['default_destination'];
        if ($default_destination === '') {
            echo '<p>No default selected. Backups currently use all connected destinations.</p>';
        }
        $destination_rows = [];
        $local_directory = mozzy_assistance_backup_directory();
        ob_start(); ?>
        <details class="mozzy-assistance-destination" data-mozzy-destination>
            <summary>
                <span class="mozzy-assistance-destination-provider" aria-label="Local Storage">
                    <span class="mozzy-assistance-provider-icon" aria-hidden="true"><svg viewBox="0 0 32 32"><rect x="3" y="5" width="26" height="22" rx="5" fill="#e85c2f"/><path d="M8 12h16M8 18h16" stroke="white" stroke-width="2"/><circle cx="23" cy="23" r="1.5" fill="white"/></svg></span>
                    <strong class="mozzy-assistance-provider-name">Local Storage</strong>
                </span>
                <span class="mozzy-assistance-destination-status is-connected"><?php echo $default_destination === 'local' ? 'Default' : 'Available'; ?></span>
            </summary>
            <div class="mozzy-assistance-destination-body">
                <p>Every backup is retained in protected local storage before any off-site copy is uploaded.</p>
                <div class="mozzy-assistance-backup-grid">
                    <div class="mozzy-assistance-field"><label>Protected location</label><code><?php echo esc_html($local_directory); ?></code></div>
                </div>
                <div class="mozzy-assistance-destination-action">
                    <?php mozzy_assistance_backup_default_control('local', true); ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-test><input type="hidden" name="action" value="mozzy_assistance_backup_test_destination"><input type="hidden" name="backup_destination" value="local"><?php wp_nonce_field('mozzy_assistance_backup_test_destination'); ?><button class="button button-secondary mozzy-storage-test" type="submit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-2 2M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l2-2"/></svg><span>Test Local Storage</span></button></form>
                </div>
            </div>
        </details>
        <?php $destination_rows['local'] = ob_get_clean(); ob_start(); ?>
        <?php $managed_connected = $connected && mozzy_assistance_backup_decrypt($settings['google_managed_grant']) !== ''; ?>
        <details class="mozzy-assistance-destination mozzy-drive-destination" id="mozzy-google-drive" data-mozzy-destination>
            <summary>
                <span class="mozzy-assistance-destination-provider" aria-label="Google Drive">
                    <span class="mozzy-assistance-provider-icon" aria-hidden="true"><span class="mozzy-assistance-provider-crop is-google-drive"><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/google-drive.webp'); ?>" alt=""></span></span>
                    <strong class="mozzy-assistance-provider-name">Google Drive</strong>
                </span>
                <?php mozzy_assistance_backup_default_control('google_drive', $connected, true); ?>
                <span class="mozzy-assistance-destination-status <?php echo $connected ? 'is-connected' : 'is-not-connected'; ?>" data-mozzy-destination-status><?php echo $connected ? 'Connected' : 'Not connected'; ?></span>
            </summary>
            <div class="mozzy-assistance-destination-body">
                <?php if ($connected) { ?><form id="mozzy-default-google_drive" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" hidden><input type="hidden" name="action" value="mozzy_assistance_backup_default_destination"><input type="hidden" name="backup_destination" value="google_drive"><input type="hidden" name="default_enabled" value="<?php echo $default_destination === 'google_drive' ? 'no' : 'yes'; ?>"><?php wp_nonce_field('mozzy_assistance_backup_default_destination'); ?></form><?php } ?>
                <div class="mozzy-drive-viewport" data-drive-viewport><div class="mozzy-drive-panels" data-drive-panels>
                    <section class="mozzy-drive-panel" data-drive-main>
                        <?php if ($connected) { ?><p class="mozzy-drive-folder"><strong>Destination:</strong> <?php echo esc_html($settings['google_folder_name']); ?> <?php if ($settings['google_folder_id'] !== '') { ?><a href="<?php echo esc_url('https://drive.google.com/drive/folders/'.rawurlencode($settings['google_folder_id'])); ?>" target="_blank" rel="noopener noreferrer">Open folder</a><?php } ?></p><?php } ?>
                        <?php if (!$managed_connected) { ?>
                        <div class="mozzy-drive-choices">
                            <?php if (mozzy_assistance_is_configured()) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-connect><input type="hidden" name="action" value="mozzy_assistance_google_managed_connect"><?php wp_nonce_field('mozzy_assistance_google_managed_connect'); ?><button class="button button-secondary" type="submit">Use Geckada-managed connection</button></form><?php } else { ?><button class="button button-secondary" type="button" disabled title="Connect this website to Geckada from Overview first">Use Geckada-managed connection</button><?php } ?>
                            <button class="button button-secondary mozzy-action-neutral" type="button" data-drive-manual-open aria-controls="geckada-drive-setup" aria-expanded="false">Manual connection</button>
                        </div>
                        <?php } ?>
                        <?php if ($connected) { ?><form class="mozzy-drive-disconnect" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_google_disconnect"><?php wp_nonce_field('mozzy_assistance_google_disconnect'); ?><button class="button button-secondary mozzy-action-disconnect" type="submit">Disconnect Google Drive</button></form><?php } ?>
                    </section>
                    <section class="mozzy-drive-panel" data-drive-manual inert aria-hidden="true">
                        <?php mozzy_assistance_cloud_drive_setup_render('backups', true); ?>
                    </section>
                </div></div>
            </div>
        </details>
        <?php $destination_rows['google_drive'] = ob_get_clean(); ?>
        <?php foreach ([
            'backblaze_b2' => ['name' => 'Backblaze B2', 'prefix' => 'b2_', 'region' => 'us-west-004', 'key_label' => 'Application key ID', 'secret_label' => 'Application key'],
            's3_compatible' => ['name' => 'S3-compatible storage', 'prefix' => 's3_', 'region' => 'us-east-1', 'key_label' => 'Access key ID', 'secret_label' => 'Secret access key'],
        ] as $storage_key => $storage) {
            $storage_connected = ! empty($providers[$storage_key]['connected']);
            $storage_prefix = $storage['prefix']; ob_start(); ?>
            <details class="mozzy-assistance-destination" data-mozzy-destination>
                <summary>
                    <span class="mozzy-assistance-destination-provider" aria-label="<?php echo esc_attr($storage['name']); ?>">
                        <span class="mozzy-assistance-provider-icon" aria-hidden="true"><span class="mozzy-assistance-provider-crop <?php echo $storage_key === 'backblaze_b2' ? 'is-backblaze' : 'is-s3'; ?>"><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/'.($storage_key === 'backblaze_b2' ? 'backblaze.webp' : 'amazon-s3.webp')); ?>" alt=""></span></span>
                        <strong class="mozzy-assistance-provider-name"><?php echo $storage_key === 'backblaze_b2' ? 'Backblaze B2' : 'Amazon S3'; ?></strong>
                    </span>
                    <span class="mozzy-assistance-destination-status <?php echo $storage_connected ? 'is-connected' : 'is-not-configured'; ?>"><?php echo $default_destination === $storage_key ? ($storage_connected ? 'Default' : 'Default · Not configured') : ($storage_connected ? 'Configured' : 'Not configured'); ?></span>
                </summary>
                <div class="mozzy-assistance-destination-body">
                    <?php mozzy_assistance_backup_default_control($storage_key, $storage_connected); ?>
                    <form id="mozzy-storage-settings-<?php echo esc_attr($storage_key); ?>" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-save>
                        <input type="hidden" name="action" value="mozzy_assistance_object_storage_settings"><input type="hidden" name="storage_provider" value="<?php echo esc_attr($storage_key); ?>"><?php wp_nonce_field('mozzy_assistance_object_storage_settings'); ?>
                        <div class="mozzy-assistance-backup-grid">
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-endpoint">Endpoint URL</label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-endpoint" type="text" name="storage_endpoint" value="<?php echo esc_attr($settings[$storage_prefix.'endpoint']); ?>" placeholder="Provider HTTPS endpoint" autocomplete="off"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-region">Region</label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-region" type="text" name="storage_region" value="<?php echo esc_attr($settings[$storage_prefix.'region']); ?>" placeholder="<?php echo esc_attr($storage['region']); ?>" autocomplete="off"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-bucket">Bucket</label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-bucket" type="text" name="storage_bucket" value="<?php echo esc_attr($settings[$storage_prefix.'bucket']); ?>" autocomplete="off"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-path">Folder path</label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-path" type="text" name="storage_path" value="<?php echo esc_attr($settings[$storage_prefix.'path']); ?>" placeholder="Geckada Backups"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-access-key"><?php echo esc_html($storage['key_label']); ?></label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-access-key" type="text" name="storage_access_key" value="<?php echo esc_attr($settings[$storage_prefix.'access_key']); ?>" autocomplete="off"></div>
                            <div class="mozzy-assistance-field"><label for="mozzy-<?php echo esc_attr($storage_key); ?>-secret-key"><?php echo esc_html($storage['secret_label']); ?></label><input id="mozzy-<?php echo esc_attr($storage_key); ?>-secret-key" type="password" name="storage_secret_key" value="" placeholder="<?php echo $settings[$storage_prefix.'secret_key'] !== '' ? 'Saved — leave blank to keep' : ''; ?>" autocomplete="new-password"></div>
                        </div>
                    </form>
                    <div class="mozzy-assistance-destination-action">
                        <button class="button button-secondary" type="submit" form="mozzy-storage-settings-<?php echo esc_attr($storage_key); ?>">Save <?php echo esc_html($storage['name']); ?> settings</button>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-mozzy-destination-test><input type="hidden" name="action" value="mozzy_assistance_backup_test_destination"><input type="hidden" name="backup_destination" value="<?php echo esc_attr($storage_key); ?>"><?php wp_nonce_field('mozzy_assistance_backup_test_destination'); ?><button class="button button-secondary mozzy-storage-test" type="submit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-2 2M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l2-2"/></svg><span>Test <?php echo esc_html($storage['name']); ?></span></button></form>
                        <?php if ($storage_connected) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_object_storage_disconnect"><input type="hidden" name="storage_provider" value="<?php echo esc_attr($storage_key); ?>"><?php wp_nonce_field('mozzy_assistance_object_storage_disconnect'); ?><button class="button button-secondary mozzy-action-disconnect" type="submit">Disconnect <?php echo esc_html($storage['name']); ?></button></form><?php } ?>
                    </div>
                </div>
            </details>
        <?php $destination_rows[$storage_key] = ob_get_clean(); } ?>
        <?php
        if (isset($destination_rows[$default_destination])) {
            // Each row is escaped when rendered above.
            echo $destination_rows[$default_destination]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            unset($destination_rows[$default_destination]);
        }
        foreach ($destination_rows as $destination_row) {
            echo $destination_row; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        ?>
        <?php mozzy_assistance_encryption_render(); ?>
        <?php mozzy_assistance_restore_render($history); ?>
        <?php foreach ($history as $item) { $delete_file = (string) ($item['filename'] ?? ''); $delete_id = 'mozzy-delete-'.substr(sha1($delete_file), 0, 12); ?>
        <dialog class="mozzy-assistance-restore-dialog mozzy-delete-dialog" id="<?php echo esc_attr($delete_id); ?>" aria-labelledby="<?php echo esc_attr($delete_id); ?>-title">
            <div class="mozzy-delete-heading"><h2 id="<?php echo esc_attr($delete_id); ?>-title">Delete this backup?</h2><button type="button" class="mozzy-guided-restore-close" data-backup-delete-close aria-label="Cancel deletion" autofocus><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div>
            <p><strong>This cannot be undone.</strong> The local backup file and its entry in Recent backups will be permanently removed. Any copies in Google Drive, Backblaze or S3 will remain there.</p>
            <p>Backup created <?php echo esc_html(wp_date('j M Y, g:i a', (int) ($item['created_at'] ?? 0))); ?> · <?php echo esc_html(size_format((int) ($item['bytes'] ?? 0), 1)); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="mozzy_assistance_backup_delete"><input type="hidden" name="file" value="<?php echo esc_attr($delete_file); ?>">
                <?php wp_nonce_field('mozzy_assistance_backup_delete_'.$delete_file); ?>
                <div class="mozzy-delete-actions"><button class="button mozzy-action-disconnect" type="submit">Delete backup</button></div>
            </form>
        </dialog>
        <?php } ?>
        <?php } ?>
    </section>
    <?php
}

function mozzy_assistance_backup_delete_local($filename)
{
    if ($filename === '' || sanitize_file_name($filename) !== $filename) { return new WP_Error('invalid_backup', 'Invalid backup.'); }
    $lock = fopen(mozzy_assistance_backup_directory().'/.worker.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) fclose($lock);
        return new WP_Error('backup_busy', 'A backup operation is busy. Try again when it finishes.');
    }
    try {
        foreach (['mozzy_assistance_backup_job', 'mozzy_assistance_restore_job', 'mozzy_assistance_recovery_job', 'mozzy_assistance_protected_update_job'] as $check) {
            if (function_exists($check) && $check()) return new WP_Error('backup_busy', 'Wait for the current backup or recovery operation to finish before deleting a backup.');
        }
        $history = (array) get_option('mozzy_assistance_backup_history', []);
        $matches = array_filter($history, function ($item) use ($filename) { return is_array($item) && ($item['filename'] ?? '') === $filename; });
        if (!$matches) return new WP_Error('missing_backup', 'That backup is no longer in the history.');
        $path = mozzy_assistance_backup_existing_file($filename);
        if (! mozzy_assistance_set_delete_files($filename)) return new WP_Error('delete_failed', 'A backup part could not be removed.');
        if ($path !== false) { wp_delete_file($path); clearstatcache(true, $path); if (is_file($path)) return new WP_Error('delete_failed', 'The backup could not be deleted. Check the storage folder permissions.'); }
        $deleted = reset($matches);
        $history = array_values(array_filter($history, function ($item) use ($filename) { return !is_array($item) || ($item['filename'] ?? '') !== $filename; }));
        if (!update_option('mozzy_assistance_backup_history', $history, false)) return new WP_Error('history_update_failed', 'The backup file was removed, but the history entry could not be updated. Try deleting it again.');
        return ['created_at' => (int) ($deleted['created_at'] ?? 0)];
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

add_action('admin_post_mozzy_assistance_backup_delete', function () {
    if (!current_user_can('manage_options')) wp_die('You are not allowed to delete backups.', '', ['response' => 403]);
    $filename = isset($_POST['file']) && is_string($_POST['file']) ? sanitize_file_name(wp_unslash($_POST['file'])) : '';
    if (!is_string($filename)) wp_die('Invalid backup.', '', ['response' => 400]);
    check_admin_referer('mozzy_assistance_backup_delete_'.$filename);
    $result = mozzy_assistance_backup_delete_local($filename);
    $message = is_wp_error($result)
        ? $result->get_error_message()
        : 'Backup from '.wp_date('j M Y, g:i a', $result['created_at']).' deleted from local storage and history. Remote copies remain in their destination.';
    mozzy_assistance_set_notice(is_wp_error($result) ? 'error' : 'success', $message);
    mozzy_assistance_backup_redirect();
});

function mozzy_assistance_backup_header_progress()
{
    $job = mozzy_assistance_backup_job();
    if (!$job) return;
    $status = (array) get_option('mozzy_assistance_backup_status', []);
    $running = true;
    $settings = mozzy_assistance_backup_settings();
    $providers = (array) mozzy_assistance_backup_providers();
    $connected_provider_labels = array_values(array_map(function ($provider) { return $provider['label']; }, array_filter($providers, function ($provider) { return !empty($provider['connected']); })));
    $next = false;
    $progress = mozzy_assistance_backup_job_progress($job);
    ?>
        <?php $default_destination = $settings['default_destination']; $feedback = mozzy_assistance_backup_feedback($job, $status); $indeterminate = $running && in_array($job['phase'], ['scan', 'verify', 'upload'], true); ?>
        <?php if ($running) { ?>
        <div class="mozzy-assistance-backup-status mozzy-assistance-progress-card" data-mozzy-backup-progress data-running="<?php echo $running ? 'yes' : 'no'; ?>" data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_assistance_backup_progress')); ?>">
            <ol class="mozzy-assistance-backup-steps" aria-label="Backup stages">
                <?php foreach (['Database', 'Site files', 'Verify & protect', 'Save backup'] as $index => $step_label) {
                    $step_state = $feedback['steps'][$index]; ?>
                    <li data-backup-step class="is-<?php echo esc_attr($step_state); ?>"<?php echo $step_state === 'current' ? ' aria-current="step"' : ''; ?>>
                        <span class="mozzy-assistance-step-dot" aria-hidden="true"><?php echo $step_state === 'complete' ? '✓' : ($step_state === 'attention' ? '!' : esc_html($index + 1)); ?></span>
                        <span><?php echo esc_html($step_label); ?></span><span class="screen-reader-text" data-step-status><?php echo esc_html(' — '.$step_state); ?></span>
                    </li>
                <?php } ?>
            </ol>
            <div class="mozzy-progress-stage-heading">
            <h3 data-progress-heading><?php echo esc_html($feedback['heading']); ?></h3>
            <small data-progress-elapsed data-elapsed-seconds="<?php echo esc_attr(max(0, time() - $feedback['started_at'])); ?>"><?php if ($feedback['started_at']) { echo 'Elapsed: '.esc_html(max(0, ($running ? time() : $feedback['finished_at']) - $feedback['started_at'])).'s'; } ?></small>
            </div>
            <p data-progress-message role="status" aria-live="polite"><?php echo esc_html($status['message'] ?? 'Ready when you are. Choose your destination, then select Back up now.'); ?></p>
            <div class="mozzy-assistance-progress-track" data-indeterminate="<?php echo $indeterminate ? 'yes' : 'no'; ?>" role="progressbar" aria-label="Estimated overall backup progress" aria-valuemin="0" aria-valuemax="100" <?php if (! $indeterminate) { ?>aria-valuenow="<?php echo esc_attr($progress); ?>"<?php } ?>>
                <span class="mozzy-assistance-progress-fill" style="width:<?php echo esc_attr($progress); ?>%"></span><span class="mozzy-assistance-progress-value"><?php echo $indeterminate ? ($job['phase'] === 'scan' ? esc_html(number_format_i18n($job['files_discovered'] ?? 0)).' files found' : ($job['phase'] === 'verify' ? 'Verifying backup' : 'Saving backup')) : esc_html($progress).'% overall · estimated'; ?></span>
            </div>
            <p class="mozzy-assistance-help" data-progress-detail><?php echo $running ? esc_html(ucfirst($job['phase'])).' · Progress is approximate. Backups continue in the background.' : 'Local recovery copies follow your retention setting.'; ?></p>
            <p class="mozzy-assistance-help" data-progress-connection role="status"></p>
            <details class="mozzy-backup-diagnostics" data-diagnostic-content <?php echo get_user_meta(get_current_user_id(), 'mozzy_show_backup_diagnostics', true) === 'yes' ? '' : 'hidden'; ?>><summary>Processing details</summary><p class="mozzy-assistance-help" data-progress-metrics>Timings appear after the next archive checkpoint.</p></details>
            <?php if ($next) { ?><small>Next scheduled run: <?php echo esc_html(wp_date('j M Y, g:i a', $next)); ?></small><?php } ?>
        </div>
        <?php } ?>
    <?php
}

add_action('wp_ajax_mozzy_diagnostics_visibility', function () {
    if (! current_user_can('manage_options')) { wp_send_json_error(['message' => 'Not allowed.'], 403); return; }
    check_ajax_referer('mozzy_diagnostics_visibility', 'nonce');
    $enabled = isset($_POST['enabled']) && sanitize_key(wp_unslash($_POST['enabled'])) === 'yes';
    update_user_meta(get_current_user_id(), 'mozzy_show_backup_diagnostics', $enabled ? 'yes' : 'no');
    wp_send_json_success(['enabled' => get_user_meta(get_current_user_id(), 'mozzy_show_backup_diagnostics', true) === 'yes']);
});
