<?php
/**
 * Backup-gated, administrator-approved WordPress updates.
 */
defined('ABSPATH') || exit;

function mozzy_assistance_protected_update_job()
{
    $job = get_option('mozzy_assistance_protected_update_job', null);

    return is_array($job) && ! empty($job['id']) ? $job : null;
}

function mozzy_assistance_protected_update_save($job)
{
    $job['updated_at'] = time();
    update_option('mozzy_assistance_protected_update_job', $job, false);
}

function mozzy_assistance_protected_update_status($state, $message, $extra = [])
{
    $status = array_merge([
        'state' => sanitize_key($state),
        'message' => sanitize_text_field($message),
        'updated_at' => time(),
    ], $extra);
    update_option('mozzy_assistance_protected_update_status', $status, false);

    $job = mozzy_assistance_protected_update_job();
    $command_id = sanitize_text_field($status['command_id'] ?? ($job['command_id'] ?? ''));
    if ($command_id !== '' && function_exists('mozzy_assistance_send')) {
        mozzy_assistance_send([
            'event' => 'maintenance_status',
            'maintenance' => [
                'command_id' => $command_id,
                'state' => $status['state'],
                'progress' => max(0, min(100, (int) ($status['progress'] ?? 0))),
                'message' => $status['message'],
                'backup_filename' => sanitize_file_name($status['backup_filename'] ?? ''),
                'results' => array_values((array) ($status['results'] ?? ($job['results'] ?? []))),
            ],
        ]);
    }
}

function mozzy_assistance_protected_update_schedule($delay = 5)
{
    if (! wp_next_scheduled('mozzy_assistance_protected_update_process')) {
        wp_schedule_single_event(time() + max(1, (int) $delay), 'mozzy_assistance_protected_update_process');
    }
}

function mozzy_assistance_protected_update_candidates($refresh = false)
{
    if (! function_exists('get_plugins')) {
        require_once ABSPATH.'wp-admin/includes/plugin.php';
    }
    if ($refresh && function_exists('mozzy_assistance_refresh_update_information')) {
        mozzy_assistance_refresh_update_information();
    }

    $candidates = [];
    $plugins = get_plugins();
    $plugin_updates = get_site_transient('update_plugins');
    $plugin_responses = is_object($plugin_updates) && isset($plugin_updates->response) ? (array) $plugin_updates->response : [];
    $mozzy_plugin = plugin_basename(dirname(__DIR__).'/mozzy-assistance.php');
    foreach ($plugin_responses as $plugin_file => $update) {
        if (! isset($plugins[$plugin_file]) || $plugin_file === $mozzy_plugin) {
            continue;
        }
        $key = 'plugin:'.$plugin_file;
        $candidates[$key] = [
            'key' => $key,
            'type' => 'plugin',
            'item' => $plugin_file,
            'slug' => function_exists('mozzy_assistance_plugin_slug') ? mozzy_assistance_plugin_slug($plugin_file) : sanitize_key(dirname($plugin_file)),
            'name' => sanitize_text_field($plugins[$plugin_file]['Name'] ?: $plugin_file),
            'from_version' => sanitize_text_field($plugins[$plugin_file]['Version'] ?? ''),
            'to_version' => mozzy_assistance_update_version($update),
        ];
    }

    $installed_themes = wp_get_themes();
    $theme_updates = get_site_transient('update_themes');
    $theme_responses = is_object($theme_updates) && isset($theme_updates->response) ? (array) $theme_updates->response : [];
    foreach ($theme_responses as $stylesheet => $update) {
        if (! isset($installed_themes[$stylesheet])) {
            continue;
        }
        $theme = $installed_themes[$stylesheet];
        $key = 'theme:'.$stylesheet;
        $candidates[$key] = [
            'key' => $key,
            'type' => 'theme',
            'item' => $stylesheet,
            'slug' => sanitize_key($stylesheet),
            'name' => sanitize_text_field($theme->get('Name') ?: $stylesheet),
            'from_version' => sanitize_text_field($theme->get('Version') ?: ''),
            'to_version' => mozzy_assistance_update_version($update),
        ];
    }

    $core_updates = get_site_transient('update_core');
    if (is_object($core_updates) && isset($core_updates->updates)) {
        foreach ((array) $core_updates->updates as $update) {
            $data = is_object($update) ? get_object_vars($update) : (array) $update;
            if (($data['response'] ?? '') !== 'upgrade') {
                continue;
            }
            $version = mozzy_assistance_update_version($update);
            $candidates['core:wordpress'] = [
                'key' => 'core:wordpress',
                'type' => 'core',
                'item' => 'wordpress',
                'slug' => 'wordpress',
                'name' => 'WordPress core',
                'from_version' => sanitize_text_field(get_bloginfo('version')),
                'to_version' => $version,
            ];
            break;
        }
    }

    return $candidates;
}

function mozzy_assistance_protected_update_progress($job)
{
    if (($job['state'] ?? '') === 'awaiting_backup') {
        $backup = function_exists('mozzy_assistance_backup_job') ? mozzy_assistance_backup_job() : null;

        return is_array($backup) ? max(1, min(49, (int) floor(mozzy_assistance_backup_job_progress($backup) / 2))) : 1;
    }
    $total = max(1, count((array) ($job['targets'] ?? [])));
    $completed = min($total, (int) ($job['target_index'] ?? 0));

    return 50 + (int) floor(($completed / $total) * 45);
}

function mozzy_assistance_protected_update_end($job, $state, $message)
{
    delete_option('mozzy_assistance_protected_update_job');
    wp_clear_scheduled_hook('mozzy_assistance_protected_update_process');
    mozzy_assistance_protected_update_status($state, $message, [
        'progress' => in_array($state, ['success', 'warning'], true) ? 100 : mozzy_assistance_protected_update_progress($job),
        'backup_filename' => sanitize_file_name($job['backup_filename'] ?? ''),
        'results' => (array) ($job['results'] ?? []),
        'command_id' => sanitize_text_field($job['command_id'] ?? ''),
    ]);

    if ($state === 'error' && function_exists('mozzy_assistance_send')) {
        mozzy_assistance_send([
            'event' => 'application_error',
            'title' => 'Protected WordPress update failed',
            'message' => sanitize_text_field($message),
            'severity' => 'high',
            'fingerprint' => 'wordpress-protected-update-'.sha1((string) ($job['id'] ?? '').'|'.$message),
        ]);
    }
}

function mozzy_assistance_protected_update_after_backup($state, $backup_job, $message)
{
    $job = mozzy_assistance_protected_update_job();
    if (! $job || ($job['state'] ?? '') !== 'awaiting_backup' || ($job['backup_job_id'] ?? '') !== ($backup_job['id'] ?? '')) {
        return;
    }
    if ($state !== 'success') {
        mozzy_assistance_protected_update_end($job, 'error', 'Updates were not started because the safety backup was not fully successful: '.$message);

        return;
    }

    $job['state'] = 'updating';
    $job['backup_filename'] = sanitize_file_name($backup_job['filename'] ?? '');
    mozzy_assistance_protected_update_save($job);
    mozzy_assistance_protected_update_status('running', 'Safety backup verified. Applying approved updates in background…', [
        'progress' => 50,
        'backup_filename' => $job['backup_filename'],
        'command_id' => sanitize_text_field($job['command_id'] ?? ''),
    ]);
    mozzy_assistance_protected_update_schedule(1);
}

function mozzy_assistance_protected_update_begin($targets, $command_id = '', $requested_by = 0, $backup_first = true)
{
    if (mozzy_assistance_protected_update_job() || mozzy_assistance_backup_job() || mozzy_assistance_restore_job() || (function_exists('mozzy_assistance_recovery_job') && mozzy_assistance_recovery_job())) {
        return new WP_Error('mozzy_update_busy', 'Wait for the current backup, recovery, restore, or protected update to finish.');
    }
    if (empty($targets)) {
        return new WP_Error('mozzy_update_empty', 'Select at least one update that is still available.');
    }

    $job = [
        'id' => wp_generate_password(20, false, false),
        'command_id' => sanitize_text_field($command_id),
        'state' => 'awaiting_backup',
        'started_at' => time(),
        'updated_at' => time(),
        'requested_by' => (int) $requested_by,
        'targets' => array_values($targets),
        'target_index' => 0,
        'results' => [],
        'backup_filename' => '',
    ];
    mozzy_assistance_protected_update_save($job);
    if (! $backup_first) {
        $job['state'] = 'updating';
        mozzy_assistance_protected_update_save($job);
        mozzy_assistance_protected_update_status('running', 'Applying approved updates without creating a backup…', [
            'progress' => 50,
            'command_id' => sanitize_text_field($command_id),
        ]);
        mozzy_assistance_protected_update_schedule(1);

        return $job;
    }
    $backup = mozzy_assistance_backup_run([
        'purpose' => 'protected_update',
        'protected_update_job_id' => $job['id'],
    ]);
    if (is_wp_error($backup)) {
        delete_option('mozzy_assistance_protected_update_job');

        return $backup;
    }
    $job['backup_job_id'] = $backup['job_id'];
    mozzy_assistance_protected_update_save($job);
    mozzy_assistance_protected_update_status('preparing', 'Creating, verifying, and uploading the safety backup before any update…', [
        'progress' => 1,
        'command_id' => sanitize_text_field($command_id),
    ]);

    return $job;
}

function mozzy_assistance_autopilot_rollback_begin($command)
{
    $command_id = sanitize_text_field($command['id'] ?? '');
    $filename = sanitize_file_name($command['backup_filename'] ?? '');
    if ($command_id === '' || $filename === '') {
        return new WP_Error('mozzy_rollback_command', 'The automatic rollback command is incomplete.');
    }
    if (mozzy_assistance_protected_update_job() || mozzy_assistance_backup_job() || mozzy_assistance_restore_job() || (function_exists('mozzy_assistance_recovery_job') && mozzy_assistance_recovery_job())) {
        return new WP_Error('mozzy_rollback_busy', 'Another backup, restore, recovery, or protected update is already running.');
    }

    $history = mozzy_assistance_restore_history_item($filename);
    if (! is_array($history) || empty($history['sha256']) || ($history['purpose'] ?? '') !== 'protected_update') {
        return new WP_Error('mozzy_rollback_history', 'The verified pre-update backup is no longer present in protected-update history.');
    }
    $validation = mozzy_assistance_restore_validate_archive($filename, $history['sha256']);
    if (is_wp_error($validation)) {
        return $validation;
    }

    $request = [
        'state' => 'awaiting_prebackup',
        'source_filename' => $filename,
        'source_sha256' => $history['sha256'],
        'requested_at' => time(),
        'requested_by' => 0,
        'autopilot_rollback' => true,
        'autopilot_command_id' => $command_id,
    ];
    update_option('mozzy_assistance_restore_request', $request, false);
    mozzy_assistance_protected_update_status('rollback_preparing', 'Verification failed. Creating a failed-state safety backup before automatic rollback…', [
        'progress' => 1,
        'backup_filename' => $filename,
        'command_id' => $command_id,
    ]);

    $backup = mozzy_assistance_backup_run([
        'purpose' => 'pre_restore',
        'restore_source' => $filename,
    ]);
    if (is_wp_error($backup)) {
        delete_option('mozzy_assistance_restore_request');

        return $backup;
    }
    $request['backup_job_id'] = $backup['job_id'];
    update_option('mozzy_assistance_restore_request', $request, false);

    return $request;
}

function mozzy_assistance_protected_update_apply_control_response($response)
{
    if (is_wp_error($response) || ! function_exists('wp_remote_retrieve_body')) {
        return;
    }
    $payload = json_decode(wp_remote_retrieve_body($response), true);
    $command = is_array($payload) && isset($payload['maintenance_control']['command']) && is_array($payload['maintenance_control']['command'])
        ? $payload['maintenance_control']['command']
        : null;
    if (! $command || empty($command['id'])) {
        return;
    }
    $type = sanitize_key($command['type'] ?? '');
    $command_id = sanitize_text_field($command['id']);
    if ($type === 'protected_maintenance_rollback') {
        if (get_option('mozzy_assistance_last_rollback_command', '') === $command_id) {
            return;
        }
        update_option('mozzy_assistance_last_rollback_command', $command_id, false);
        $result = mozzy_assistance_autopilot_rollback_begin($command);
        if (is_wp_error($result)) {
            mozzy_assistance_protected_update_status('rollback_error', 'Automatic rollback could not start: '.$result->get_error_message(), [
                'progress' => 0,
                'backup_filename' => sanitize_file_name($command['backup_filename'] ?? ''),
                'command_id' => $command_id,
            ]);
        }

        return;
    }
    if ($type !== 'protected_maintenance' || get_option('mozzy_assistance_last_maintenance_command', '') === $command_id) {
        return;
    }
    update_option('mozzy_assistance_last_maintenance_command', $command_id, false);

    $available = mozzy_assistance_protected_update_candidates(true);
    $targets = [];
    foreach ((array) ($command['targets'] ?? []) as $requested) {
        $match = null;
        foreach ($available as $candidate) {
            if (($candidate['type'] ?? '') === ($requested['type'] ?? '')
                && ($candidate['slug'] ?? '') === ($requested['slug'] ?? '')
                && ($candidate['to_version'] ?? '') === ($requested['to_version'] ?? '')) {
                $match = $candidate;
                break;
            }
        }
        if (! $match) {
            mozzy_assistance_protected_update_status('rejected', 'An approved update is no longer available at the selected version. Sync inventory and review again.', [
                'progress' => 0,
                'command_id' => $command_id,
            ]);

            return;
        }
        $targets[] = $match;
    }

    $result = mozzy_assistance_protected_update_begin($targets, $command_id, 0, ($command['backup_first'] ?? true) !== false);
    if (is_wp_error($result)) {
        mozzy_assistance_protected_update_status('rejected', $result->get_error_message(), [
            'progress' => 0,
            'command_id' => $command_id,
        ]);
    }
}

function mozzy_assistance_protected_update_core_offer($target_version)
{
    $updates = get_site_transient('update_core');
    foreach ((array) (is_object($updates) && isset($updates->updates) ? $updates->updates : []) as $offer) {
        $data = is_object($offer) ? get_object_vars($offer) : (array) $offer;
        if (($data['response'] ?? '') === 'upgrade' && mozzy_assistance_update_version($offer) === $target_version) {
            return $offer;
        }
    }

    return null;
}

function mozzy_assistance_protected_update_apply($target)
{
    require_once ABSPATH.'wp-admin/includes/file.php';
    require_once ABSPATH.'wp-admin/includes/misc.php';
    require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
    require_once ABSPATH.'wp-admin/includes/update.php';
    $skin = new Automatic_Upgrader_Skin;

    $GLOBALS['mozzy_assistance_protected_update_running'] = true;
    try {
        if ($target['type'] === 'plugin') {
            $result = (new Plugin_Upgrader($skin))->upgrade($target['item']);
        } elseif ($target['type'] === 'theme') {
            $result = (new Theme_Upgrader($skin))->upgrade($target['item']);
        } elseif ($target['type'] === 'core') {
            $offer = mozzy_assistance_protected_update_core_offer($target['to_version']);
            if ($offer === null) {
                return new WP_Error('mozzy_update_offer_missing', 'The approved WordPress core update is no longer available.');
            }
            $result = (new Core_Upgrader($skin))->upgrade($offer);
        } else {
            return new WP_Error('mozzy_update_type', 'The protected update type is not supported.');
        }
    } finally {
        $GLOBALS['mozzy_assistance_protected_update_running'] = false;
    }

    if (is_wp_error($result)) {
        return $result;
    }
    if ($result === false || $result === null) {
        return new WP_Error('mozzy_update_failed', 'WordPress did not complete the update.');
    }

    return true;
}

function mozzy_assistance_protected_update_installed_version($target)
{
    if ($target['type'] === 'plugin') {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH.'wp-admin/includes/plugin.php';
        }
        wp_clean_plugins_cache(true);
        $plugins = get_plugins();

        return isset($plugins[$target['item']]['Version']) ? sanitize_text_field($plugins[$target['item']]['Version']) : '';
    }
    if ($target['type'] === 'theme') {
        wp_clean_themes_cache(true);

        return sanitize_text_field(wp_get_theme($target['item'])->get('Version'));
    }

    return sanitize_text_field(get_bloginfo('version'));
}

function mozzy_assistance_protected_update_health()
{
    global $wpdb;
    // A live database probe is required after applying protected updates.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    if ((string) $wpdb->get_var('SELECT 1') !== '1') {
        return new WP_Error('mozzy_update_database_health', 'The database health check failed after updating.');
    }
    // These are WordPress core files, so their canonical base is the installation
    // root. plugin_dir_path() would incorrectly inspect the Mozzy plugin instead.
    foreach (['index.php', 'wp-settings.php'] as $required) {
        if (! is_file(ABSPATH.$required) || ! is_readable(ABSPATH.$required)) {
            return new WP_Error('mozzy_update_file_health', 'A required WordPress file is missing or unreadable after updating: '.$required);
        }
    }

    return true;
}

function mozzy_assistance_protected_update_process()
{
    $job = mozzy_assistance_protected_update_job();
    if (! $job || ($job['state'] ?? '') !== 'updating') {
        return;
    }
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        // A bounded update worker needs enough time to complete one core upgrader operation.
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        @set_time_limit(120);
    }

    $index = (int) ($job['target_index'] ?? 0);
    $targets = (array) ($job['targets'] ?? []);
    if ($index < count($targets)) {
        $target = $targets[$index];
        $available = mozzy_assistance_protected_update_candidates(false);
        if (! isset($available[$target['key']]) || ($available[$target['key']]['to_version'] ?? '') !== $target['to_version']) {
            mozzy_assistance_protected_update_end($job, 'error', $target['name'].' update offer changed after approval. No further updates were applied; review the new version and start a new protected update.');

            return;
        }
        $result = mozzy_assistance_protected_update_apply($target);
        if (is_wp_error($result)) {
            mozzy_assistance_protected_update_end($job, 'error', $target['name'].' update failed. '.($job['backup_filename'] ? 'Restore safety backup '.$job['backup_filename'].' if the site is unhealthy. ' : 'No safety backup was created for this run. ').$result->get_error_message());

            return;
        }
        $installed = mozzy_assistance_protected_update_installed_version($target);
        if ($installed === '' || version_compare($installed, $target['to_version'], '<')) {
            mozzy_assistance_protected_update_end($job, 'error', $target['name'].' did not reach approved version '.$target['to_version'].'. '.($job['backup_filename'] ? 'Restore safety backup '.$job['backup_filename'].' if needed.' : 'No safety backup was created for this run.'));

            return;
        }
        $job['results'][] = [
            'type' => $target['type'],
            'name' => $target['name'],
            'from_version' => $target['from_version'],
            'to_version' => $installed,
            'status' => 'updated',
        ];
        $job['target_index'] = $index + 1;
        mozzy_assistance_protected_update_save($job);
        mozzy_assistance_protected_update_status('running', 'Updated '.$target['name'].' to '.$installed.'. Continuing approved updates…', [
            'progress' => mozzy_assistance_protected_update_progress($job),
            'backup_filename' => $job['backup_filename'],
            'results' => $job['results'],
        ]);
        mozzy_assistance_protected_update_schedule(3);

        return;
    }

    $health = mozzy_assistance_protected_update_health();
    if (is_wp_error($health)) {
        mozzy_assistance_protected_update_end($job, 'error', $health->get_error_message().($job['backup_filename'] ? ' Restore safety backup '.$job['backup_filename'].'.' : ' No safety backup was created for this run.'));

        return;
    }
    $inventory = function_exists('mozzy_assistance_inventory') ? mozzy_assistance_inventory() : null;
    if (function_exists('mozzy_assistance_response_ok') && ! mozzy_assistance_response_ok($inventory)) {
        mozzy_assistance_protected_update_end($job, 'warning', 'All approved updates completed and passed health checks, but Mozzy inventory could not be synced. Use Sync software inventory to retry.');

        return;
    }
    mozzy_assistance_protected_update_end($job, 'success', 'All approved updates completed and passed database and filesystem health checks.');
}

function mozzy_assistance_protected_update_recover()
{
    $job = mozzy_assistance_protected_update_job();
    if ($job && ($job['state'] ?? '') === 'updating' && (int) ($job['updated_at'] ?? 0) < time() - 180 && ! wp_next_scheduled('mozzy_assistance_protected_update_process')) {
        mozzy_assistance_protected_update_schedule(1);
    }
}

add_action('mozzy_assistance_backup_job_finished', 'mozzy_assistance_protected_update_after_backup', 20, 3);
add_action('mozzy_assistance_protected_update_process', 'mozzy_assistance_protected_update_process');
add_action('init', 'mozzy_assistance_protected_update_recover');
add_filter('upgrader_pre_install', function ($response) {
    $job = mozzy_assistance_protected_update_job();
    if ($job && empty($GLOBALS['mozzy_assistance_protected_update_running'])) {
        return new WP_Error('mozzy_protected_update_locked', 'Mozzy Assistance has locked software installation while a protected update workflow is active.');
    }

    return $response;
}, 10, 1);

add_action('admin_post_mozzy_assistance_protected_update_start', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to run protected updates.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_protected_update_start');
    if (empty($_POST['protected_update_confirmation'])) {
        mozzy_assistance_set_notice('error', 'Confirm that Mozzy must verify a safety backup before updating.');
        mozzy_assistance_backup_redirect();
    }
    $requested = isset($_POST['protected_updates'])
        ? array_map('sanitize_text_field', (array) wp_unslash($_POST['protected_updates']))
        : [];
    $available = mozzy_assistance_protected_update_candidates(true);
    $targets = [];
    foreach (array_unique($requested) as $key) {
        if (isset($available[$key]) && ! empty($available[$key]['to_version'])) {
            $targets[] = $available[$key];
        }
    }
    if ($targets === []) {
        mozzy_assistance_set_notice('error', 'Select at least one update that is still available.');
        mozzy_assistance_backup_redirect();
    }
    $capabilities = ['plugin' => 'update_plugins', 'theme' => 'update_themes', 'core' => 'update_core'];
    foreach ($targets as $target) {
        if (! current_user_can($capabilities[$target['type']])) {
            wp_die(esc_html__('You are not allowed to update all selected software.', 'mozzy-assistance'));
        }
    }

    $result = mozzy_assistance_protected_update_begin($targets, '', get_current_user_id());
    if (is_wp_error($result)) {
        mozzy_assistance_set_notice('error', 'Protected updates could not start: '.$result->get_error_message());
        mozzy_assistance_backup_redirect();
    }
    mozzy_assistance_set_notice('success', 'Protected updates accepted. No software will change until the safety backup is verified.');
    mozzy_assistance_backup_redirect();
});

add_action('admin_post_mozzy_assistance_protected_update_cancel', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to cancel protected updates.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_protected_update_cancel');
    $job = mozzy_assistance_protected_update_job();
    if ($job && ($job['state'] ?? '') === 'awaiting_backup') {
        delete_option('mozzy_assistance_protected_update_job');
        mozzy_assistance_protected_update_status('cancelled', 'Protected update request cancelled. Its safety backup may continue, but no updates will run.', ['progress' => 0]);
        mozzy_assistance_set_notice('success', 'Protected updates cancelled before any software changes.');
    } else {
        mozzy_assistance_set_notice('error', 'Updates have started and can no longer be cancelled safely.');
    }
    mozzy_assistance_backup_redirect();
});

function mozzy_assistance_protected_update_render()
{
    if (!mozzy_assistance_access_allowed('owner')) return;
    $job = mozzy_assistance_protected_update_job();
    $status = (array) get_option('mozzy_assistance_protected_update_status', []);
    $candidates = $job ? [] : mozzy_assistance_protected_update_candidates(false);
    ?>
    <section class="mozzy-assistance-backup mozzy-assistance-updates" aria-labelledby="mozzy-updates-title"<?php echo $job ? ' data-mozzy-auto-refresh' : ''; ?>>
        <h2 id="mozzy-updates-title">Protected updates</h2>
        <p>Apply administrator-approved plugin, theme, and WordPress core updates only after a new full backup is verified. Connected remote storage must also succeed. Updates run one at a time and finish with inventory, database, and filesystem checks.</p>
        <?php if ($job || ! empty($status['message'])) {
            $progress = $job ? mozzy_assistance_protected_update_progress($job) : (int) ($status['progress'] ?? 0); ?>
            <div class="mozzy-assistance-backup-status"><strong>Protected update workflow</strong><br><?php echo esc_html($status['message'] ?? 'Preparing protected updates…'); ?><?php if ($job) { ?><progress max="100" value="<?php echo esc_attr($progress); ?>" aria-label="Protected update progress: <?php echo esc_attr($progress); ?> percent"></progress><small><?php echo esc_html($progress); ?>% · <?php echo esc_html(($job['state'] ?? '') === 'awaiting_backup' ? 'Safety backup' : 'Applying updates'); ?></small><?php } ?><?php if (! empty($status['backup_filename'])) { ?><br><small>Rollback archive: <?php echo esc_html($status['backup_filename']); ?></small><?php } ?></div>
        <?php } ?>
        <?php if ($job && ($job['state'] ?? '') === 'awaiting_backup') { ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_protected_update_cancel"><?php wp_nonce_field('mozzy_assistance_protected_update_cancel'); ?><button class="button button-secondary" type="submit">Cancel before updates</button></form>
        <?php } elseif (! $job && $candidates !== []) { ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="mozzy_assistance_protected_update_start"><?php wp_nonce_field('mozzy_assistance_protected_update_start'); ?>
                <table class="widefat striped"><thead><tr><th class="check-column"></th><th>Software</th><th>Installed</th><th>Approved target</th></tr></thead><tbody>
                <?php foreach ($candidates as $candidate) { ?><tr><th class="check-column"><input type="checkbox" name="protected_updates[]" value="<?php echo esc_attr($candidate['key']); ?>" aria-label="Select <?php echo esc_attr($candidate['name']); ?>"></th><td><strong><?php echo esc_html($candidate['name']); ?></strong><br><small><?php echo esc_html(ucfirst($candidate['type'])); ?></small></td><td><?php echo esc_html($candidate['from_version']); ?></td><td><?php echo esc_html($candidate['to_version']); ?></td></tr><?php } ?>
                </tbody></table>
                <p><label><input type="checkbox" name="protected_update_confirmation" value="1" required> I understand updates start only after the new safety backup and any connected remote upload succeed.</label></p>
                <button class="button button-primary" type="submit">Back up, verify, and update selected</button>
            </form>
        <?php } elseif (! $job) { ?>
            <p><strong>No pending updates were found.</strong> Sync software inventory to refresh WordPress update information.</p>
        <?php } ?>
    </section>
    <?php
}
