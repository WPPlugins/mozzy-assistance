<?php
/**
 * Resumable background job runner for Geckada backups.
 */
defined('ABSPATH') || exit;
require_once __DIR__.'/zip.php';

// Native streams are required to build multi-gigabyte archives incrementally.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_chmod
// Exception messages are internal job failures and are escaped when rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

function mozzy_assistance_backup_job()
{
    $job = get_option('mozzy_assistance_backup_job', null);

    return is_array($job) && ! empty($job['id']) ? $job : null;
}

function mozzy_assistance_backup_cancel_requested($job)
{
    if (function_exists('wp_cache_delete')) {
        wp_cache_delete('mozzy_assistance_backup_cancel_request', 'options');
    }
    return ! empty($job['cancel_requested']) || get_option('mozzy_assistance_backup_cancel_request', '') === $job['id'];
}

function mozzy_assistance_backup_request_cancel()
{
    $job = mozzy_assistance_backup_job();
    if (! $job) {
        return false;
    }
    // Store separately so an in-flight worker cannot overwrite the request.
    update_option('mozzy_assistance_backup_cancel_request', $job['id'], false);
    mozzy_assistance_backup_job_schedule(1);
    mozzy_assistance_backup_process();
    return true;
}

function mozzy_assistance_backup_job_save($job, $progress = true)
{
    if ($progress) {
        $job['updated_at'] = time();
    }
    update_option('mozzy_assistance_backup_job', $job, false);
}

function mozzy_assistance_backup_job_schedule($delay = 1)
{
    if (! wp_next_scheduled('mozzy_assistance_backup_process')) {
        wp_schedule_single_event(time() + max(1, (int) $delay), 'mozzy_assistance_backup_process');
    }
}

/** A durable work position, excluding timestamps and retry bookkeeping. */
function mozzy_assistance_backup_checkpoint($job)
{
    $position = [];
    foreach (['phase', 'table_index', 'table_offset', 'database_bytes', 'scan_directory', 'scan_skip', 'manifest_bytes', 'archive_offset', 'files_archived', 'encrypt_input_offset'] as $key) {
        $position[$key] = $job[$key] ?? null;
    }
    $position['group'] = [$job['group_index'] ?? 0, $job['group_offset'] ?? 0, $job['group_bytes'] ?? 0, $job['group_ready'] ?? false];
    $position['set'] = [$job['set_db_offset'] ?? 0, $job['set_file_offset'] ?? 0, count($job['set_parts'] ?? []), $job['set_pending']['phase'] ?? '', $job['set_pending']['encrypt_input_offset'] ?? 0];
    return hash('sha256', wp_json_encode($position));
}

/** Bounded diagnostic history: no credentials, SQL, or file contents. */
function mozzy_assistance_backup_diagnostic($job, $event, $extra = [])
{
    $report = get_option('mozzy_assistance_backup_diagnostics', []);
    if (! is_array($report) || ($report['job_id'] ?? '') !== $job['id']) {
        $report = ['job_id' => $job['id'], 'started_at' => $job['started_at'],
            'connector_version' => defined('MOZZY_ASSISTANCE_VERSION') ? MOZZY_ASSISTANCE_VERSION : '',
            'php_version' => PHP_VERSION, 'zip_version' => phpversion('zip') ?: '',
            'memory_limit' => ini_get('memory_limit'), 'execution_limit' => ini_get('max_execution_time'),
            'sodium_available' => extension_loaded('sodium'),
            'opcache_enabled' => function_exists('opcache_get_status') && ! empty((@opcache_get_status(false))['opcache_enabled']), 'events' => []];
    }
    $report['events'][] = array_merge(['at' => time(), 'event' => $event, 'phase' => $job['phase'],
        'files_archived' => (int) ($job['files_archived'] ?? 0),
        'checkpoint_attempts' => (int) ($job['checkpoint_attempts'] ?? 0),
        'archive_restarts' => (int) ($job['archive_restarts'] ?? 0)], $extra);
    $report['totals'] = $report['totals'] ?? ['batches' => 0, 'work_seconds' => 0, 'queue_wait_seconds' => 0, 'archive_close_seconds' => 0, 'failed_attempts' => 0];
    if ($event === 'started') { $report['totals']['queue_wait_seconds'] += (int) ($extra['queue_wait_seconds'] ?? 0); }
    if ($event === 'retry') { $report['totals']['failed_attempts']++; }
    if ($event === 'checkpoint') {
        $report['totals']['batches']++;
        $report['totals']['work_seconds'] += (float) ($extra['work_seconds'] ?? 0);
        $report['totals']['archive_close_seconds'] += ((int) ($extra['archive']['close_ms'] ?? 0)) / 1000;
    }
    if ($event === 'checkpoint') {
        $report['totals']['upload_seconds'] = ($report['totals']['upload_seconds'] ?? 0) + (float) ($extra['upload_seconds'] ?? 0);
        $phase = $extra['phase'] ?? $job['phase'];
        $report['phase_seconds'][$phase] = ($report['phase_seconds'][$phase] ?? 0) + (float) ($extra['work_seconds'] ?? 0);
    }
    $report['events'] = array_slice($report['events'], -60);
    update_option('mozzy_assistance_backup_diagnostics', $report, false);
}

/** Save the attempt BEFORE work, so fatal exits cannot reset the retry limit. */
function mozzy_assistance_backup_worker_begin(&$job)
{
    $key = mozzy_assistance_backup_checkpoint($job);
    $job['checkpoint_attempts'] = ($job['checkpoint_key'] ?? '') === $key ? (int) ($job['checkpoint_attempts'] ?? 0) + 1 : 1;
    $job['checkpoint_key'] = $key;
    if ($job['checkpoint_attempts'] > 3) {
        mozzy_assistance_backup_job_end($job, 'error', 'Backup stopped: the same step could not finish after three attempts. Download the backup diagnostics and check PHP errors, disk space and hosting limits.', true);
        return false;
    }
    $job['worker_started_at'] = time();
    $job['last_queue_wait_seconds'] = max(0, time() - (int) ($job['next_batch_at'] ?? time()));
    mozzy_assistance_backup_job_save($job, false);
    mozzy_assistance_backup_diagnostic($job, 'started', ['queue_wait_seconds' => $job['last_queue_wait_seconds']]);
    return true;
}

/** Retry the committed ZIP where possible; bound full rebuilds across successful batches. */
function mozzy_assistance_backup_worker_failed(&$job, $message)
{
    $job['worker_started_at'] = 0;
    $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
    $job['last_error'] = sanitize_text_field($message);
    $can_retry = (int) ($job['checkpoint_attempts'] ?? 0) < 3;
    if (empty($job['archive_format']) && in_array($job['phase'], ['archive', 'verify'], true)) {
        $zip = mozzy_assistance_zip_archive();
        $valid = is_file($job['zip_path']) && $zip->open($job['zip_path'], MOZZY_ZIP_CHECKCONS) === true;
        if ($valid) { $zip->close(); }
        // Verification errors concern the completed artifact, not an add-file checkpoint.
        if (! $valid || $job['phase'] === 'verify') {
            $job['archive_restarts'] = (int) ($job['archive_restarts'] ?? 0) + 1;
            $can_retry = $can_retry && $job['archive_restarts'] < 3;
            if ($can_retry) {
                if (is_file($job['zip_path'])) { wp_delete_file($job['zip_path']); }
                $job['phase'] = 'archive';
                $job['archive_initialized'] = false;
                $job['archive_offset'] = 0;
                $job['files_archived'] = 0;
            }
        }
        // A smaller retry limits queued compression on constrained hosts.
        $job['archive_batch_limit'] = max(50, (int) floor(($job['archive_batch_limit'] ?? 1000) / 2));
    }
    mozzy_assistance_backup_diagnostic($job, 'retry', ['error' => $job['last_error']]);
    if (! $can_retry) {
        mozzy_assistance_backup_job_end($job, 'error', 'Backup stopped after repeated failures: '.$job['last_error'].' Download the backup diagnostics for details.', true);
        return;
    }
    $job['next_batch_at'] = time() + 60;
    mozzy_assistance_backup_job_save($job, false);
    mozzy_assistance_backup_status('retrying', 'Backup step failed. Retrying in 60 seconds: '.$job['last_error'], [
        'job_id' => $job['id'], 'phase' => $job['phase'], 'started_at' => $job['started_at'],
        'progress' => mozzy_assistance_backup_job_progress($job), 'attempt' => $job['checkpoint_attempts'] ?? 0,
    ]);
    wp_clear_scheduled_hook('mozzy_assistance_backup_process');
    mozzy_assistance_backup_job_schedule(60);
}

function mozzy_assistance_backup_worker_state($job, $active = false)
{
    if (! $job) { return 'ready'; }
    if ($active) { return 'processing'; }
    if (! empty($job['last_error']) && (int) ($job['next_batch_at'] ?? 0) > time()) { return 'retrying'; }
    if (time() - (int) ($job['updated_at'] ?? $job['started_at']) > 120) { return 'stalled'; }
    return 'waiting';
}

function mozzy_assistance_backup_worker_active()
{
    $handle = fopen(mozzy_assistance_backup_directory().'/.worker.lock', 'c');
    if (! is_resource($handle)) { return false; }
    $free = flock($handle, LOCK_EX | LOCK_NB);
    if ($free) { flock($handle, LOCK_UN); }
    fclose($handle);
    return ! $free;
}

function mozzy_assistance_backup_compress_entry($zip, $path, $name)
{
    // Recompressing already compressed media consumes CPU for little space saving.
    $stored = in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'm4v', 'mov', 'webm', 'mp3', 'm4a', 'aac', 'ogg', 'flac', 'zip', 'gz', 'bz2', 'xz', '7z', 'rar', 'woff', 'woff2'], true);
    if (! $zip->setCompressionName($name, $stored ? MOZZY_ZIP_CM_STORE : MOZZY_ZIP_CM_DEFLATE, $stored ? 0 : 1)) {
        throw new RuntimeException('The compression settings could not be applied to a backup entry.');
    }
}

// Keep CPU work bounded without imposing a fixed file-count delay on fast hosts.
function mozzy_assistance_backup_batch_budget()
{
    $seconds = max(0.25, min(8, (float) apply_filters('mozzy_assistance_backup_batch_seconds', 4)));
    $limit = trim((string) ini_get('memory_limit'));
    $bytes = (int) $limit;
    $unit = strtolower(substr($limit, -1));
    if ($unit === 'g') {
        $bytes *= 1024 * 1024 * 1024;
    } elseif ($unit === 'm') {
        $bytes *= 1024 * 1024;
    } elseif ($unit === 'k') {
        $bytes *= 1024;
    }
    return [
        'deadline' => microtime(true) + $seconds,
        'memory_ceiling' => $bytes > 0 ? max(0, $bytes - max(16 * 1024 * 1024, (int) ($bytes * 0.15))) : PHP_INT_MAX,
    ];
}

function mozzy_assistance_backup_batch_has_capacity($budget)
{
    return microtime(true) < $budget['deadline'] && memory_get_usage(true) < $budget['memory_ceiling'];
}

function mozzy_assistance_backup_archive_batch_limit($previous_limit, $seconds)
{
    // Grow gradually; include ZipArchive::close(), where compression actually runs.
    $factor = max(0.25, min(2, 2 / max(0.01, (float) $seconds)));
    return max(50, min(5000, (int) floor($previous_limit * $factor)));
}

function mozzy_assistance_backup_job_progress($job)
{
    $phase = isset($job['phase']) ? $job['phase'] : 'preparing';
    if ($phase === 'database') {
        if (! empty($job['database_estimates'])) {
            $total_rows = 0;
            $completed_rows = 0;
            foreach ((array) $job['tables'] as $index => $table) {
                $estimate = max(1, (int) ($job['database_estimates'][$table[0]] ?? 1));
                $total_rows += $estimate;
                if ($index < (int) $job['table_index']) {
                    $completed_rows += $estimate;
                } elseif ($index === (int) $job['table_index']) {
                    // Metadata row counts are estimates, so reserve the final
                    // part of this table until its export actually finishes.
                    $completed_rows += min($estimate * 0.95, (int) ($job['table_offset'] ?? 0));
                }
            }
            return min(30, 5 + (int) floor(25 * $completed_rows / max(1, $total_rows)));
        }
        $total = max(1, count((array) ($job['tables'] ?? [])));

        return min(30, 5 + (int) floor(((int) ($job['table_index'] ?? 0) / $total) * 25));
    }
    if ($phase === 'scan') {
        return 35;
    }
    if ($phase === 'archive') {
        $size = ! empty($job['manifest_path']) && file_exists($job['manifest_path']) ? filesize($job['manifest_path']) : 0;
        $ratio = $size > 0 ? min(1, ((int) ($job['archive_offset'] ?? 0)) / $size) : 1;

        return 40 + (int) floor($ratio * 40);
    }
    if ($phase === 'verify') {
        return 85;
    }
    if ($phase === 'encrypt') {
        $size = ! empty($job['zip_path']) && file_exists($job['zip_path']) ? filesize($job['zip_path']) : 0;
        $ratio = $size > 0 ? min(1, (int) ($job['encrypt_input_offset'] ?? 0) / $size) : 0;

        return 86 + (int) floor($ratio * 8);
    }
    if ($phase === 'upload') {
        return 95;
    }

    return 1;
}

function mozzy_assistance_backup_job_message($job)
{
    $phase = isset($job['phase']) ? $job['phase'] : 'preparing';
    if ($phase === 'database') {
        return 'Exporting database table '.min(count((array) $job['tables']), ((int) $job['table_index']) + 1).' of '.count((array) $job['tables']).'… '.number_format_i18n((int) ($job['table_offset'] ?? 0)).' rows exported in this table · '.size_format((int) ($job['database_bytes'] ?? 0), 1).' written.';
    }
    if ($phase === 'scan') {
        return 'Discovering site files… '.number_format_i18n((int) ($job['files_discovered'] ?? 0)).' found.';
    }
    if ($phase === 'archive') {
        if (! empty($job['archive_format'])) { return 'Creating backup parts… '.count($job['set_parts']).' parts ready · '.number_format_i18n((int) $job['files_archived']).' files packed.'; }
        return 'Adding files to the ZIP archive… '.number_format_i18n((int) ($job['files_archived'] ?? 0)).' complete.';
    }
    if ($phase === 'verify') {
        return 'Verifying the completed archive and calculating its checksum…';
    }
    if ($phase === 'encrypt') {
        return 'Encrypting and authenticating the verified archive in resumable chunks…';
    }
    if ($phase === 'upload') {
        return 'Saving the verified backup to your selected destination…';
    }

    return 'Preparing the background backup…';
}

function mozzy_assistance_backup_feedback($job, $status)
{
    $phase = $job['phase'] ?? ($status['phase'] ?? '');
    $state = $job ? (($status['state'] ?? '') === 'retrying' ? 'retrying' : 'running') : ($status['state'] ?? 'ready');
    $steps = ['preparing' => 1, 'database' => 1, 'scan' => 2, 'archive' => 2, 'verify' => 3, 'encrypt' => 3, 'upload' => 4];
    $step = $steps[$phase] ?? 0;
    if ($state === 'success' || $state === 'warning') {
        $step = 4;
    }
    $headings = ['database' => 'Backing up your database', 'scan' => 'Finding your site files', 'archive' => 'Packing your site files', 'verify' => 'Checking your backup', 'encrypt' => 'Encrypting your backup', 'upload' => 'Saving your backup'];
    return [
        'step' => $step,
        'heading' => $job ? ($headings[$phase] ?? 'Preparing your backup') : (['success' => 'Your backup is ready', 'warning' => 'Backup needs attention', 'error' => 'Backup could not finish', 'cancelled' => 'Backup cancelled'][$state] ?? 'Ready to back up'),
        'steps' => array_map(function ($number) use ($step, $state, $job) {
            if ($state === 'success' || $number < $step) {
                return 'complete';
            }
            if ($number === $step) {
                if (in_array($state, ['error', 'warning', 'cancelled', 'retrying'], true)) {
                    return 'attention';
                }
                return $job ? 'current' : 'upcoming';
            }
            return 'upcoming';
        }, [1, 2, 3, 4]),
        'started_at' => (int) ($job['started_at'] ?? ($status['started_at'] ?? 0)),
        'finished_at' => $job ? 0 : (int) ($status['updated_at'] ?? 0),
    ];
}

function mozzy_assistance_backup_job_publish($job, $state = 'running')
{
    mozzy_assistance_backup_status($state, mozzy_assistance_backup_job_message($job), [
        'job_id' => $job['id'],
        'phase' => $job['phase'],
        'progress' => mozzy_assistance_backup_job_progress($job),
        'files_discovered' => (int) ($job['files_discovered'] ?? 0),
        'files_archived' => (int) ($job['files_archived'] ?? 0),
        'started_at' => (int) $job['started_at'],
    ]);
}

function mozzy_assistance_backup_job_cleanup_files($job, $remove_archive = false)
{
    if (! empty($job['archive_format'])) {
        if ($remove_archive) { mozzy_assistance_set_delete_files($job['filename']); }
        foreach (glob(mozzy_assistance_backup_directory().'/.set-*'.$job['id'].'*') ?: [] as $plain) { if (is_file($plain)) { wp_delete_file($plain); } }
    }
    $directory = realpath(mozzy_assistance_backup_directory());
    if ($directory === false) {
        return;
    }

    if (! empty($job['manifest_path']) && dirname($job['manifest_path']) === $directory && is_file($job['manifest_path'].'.grouped')) { wp_delete_file($job['manifest_path'].'.grouped'); }
    foreach (['database_path', 'manifest_path'] as $key) {
        $path = ! empty($job[$key]) ? realpath($job[$key]) : false;
        if ($path !== false && dirname($path) === $directory && is_file($path)) {
            wp_delete_file($path);
        }
    }

    if (! empty($job['encryption']) && $job['encryption'] === 'yes' && ! empty($job['zip_path'])) {
        $path = realpath($job['zip_path']);
        if ($path !== false && dirname($path) === $directory && is_file($path)) {
            wp_delete_file($path);
        }
    }

    $archive_path = ! empty($job['encryption']) && $job['encryption'] === 'yes' ? ($job['encrypted_path'] ?? '') : ($job['zip_path'] ?? '');
    if ($remove_archive && $archive_path !== '') {
        $path = realpath($archive_path);
        if ($path !== false && dirname($path) === $directory && is_file($path)) {
            wp_delete_file($path);
        }
    }
}

function mozzy_assistance_backup_job_end($job, $state, $message, $remove_archive = false)
{
    mozzy_assistance_backup_diagnostic($job, $state, ['message' => sanitize_text_field($message)]);
    mozzy_assistance_backup_job_cleanup_files($job, $remove_archive);
    delete_option('mozzy_assistance_backup_job');
    delete_option('mozzy_assistance_backup_lock');
    wp_clear_scheduled_hook('mozzy_assistance_backup_process');
    mozzy_assistance_backup_status($state, $message, [
        'job_id' => $job['id'],
        'phase' => $job['phase'],
        'started_at' => $job['started_at'],
        'progress' => in_array($state, ['success', 'warning'], true) ? 100 : mozzy_assistance_backup_job_progress($job),
        'filename' => isset($job['filename']) ? $job['filename'] : '',
        'bytes' => ! empty($job['filename']) && file_exists(mozzy_assistance_backup_directory().'/'.$job['filename'])
            ? filesize(mozzy_assistance_backup_directory().'/'.$job['filename']) + array_sum(array_column($job['set_parts'] ?? [], 'bytes'))
            : 0,
        'command_id' => $job['context']['command_id'] ?? '',
        'purpose' => $job['context']['purpose'] ?? 'manual',
        'context' => $job['context'] ?? [],
        'destinations' => $job['destination_labels'] ?? [],
        'destination_errors' => $job['destination_errors'] ?? [],
    ]);
    do_action('mozzy_assistance_backup_job_finished', $state, $job, $message);
}

function mozzy_assistance_backup_root_relative_path($path)
{
    // Full-site backups are intentionally relative to the WordPress installation
    // root. Plugin and uploads directory APIs identify components, not this root.
    $root = trailingslashit(wp_normalize_path(ABSPATH));
    $path = wp_normalize_path($path);

    return strpos(trailingslashit($path), $root) === 0 ? trim(substr($path, strlen($root)), '/') : '';
}

function mozzy_assistance_backup_file_selection($settings)
{
    $uploads = wp_upload_dir(null, false);
    $active_plugins = array_values((array) ($GLOBALS['geckada_restore_original_options']['active_plugins'] ?? get_option('active_plugins', [])));
    if (is_multisite()) {
        $active_plugins = array_merge($active_plugins, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    }
    $plugin_paths = [];
    foreach (array_unique($active_plugins) as $plugin) {
        $plugin = wp_normalize_path((string) $plugin);
        $plugin_root = dirname($plugin) === '.' ? $plugin : dirname($plugin);
        $relative = mozzy_assistance_backup_root_relative_path(trailingslashit(WP_PLUGIN_DIR).$plugin_root);
        if ($relative !== '') {
            $plugin_paths[] = $relative;
        }
    }
    $theme_paths = [];
    foreach (array_unique(array_filter([$GLOBALS['geckada_restore_original_options']['stylesheet']??get_stylesheet(), $GLOBALS['geckada_restore_original_options']['template']??get_template()])) as $theme) {
        $relative = mozzy_assistance_backup_root_relative_path(trailingslashit($GLOBALS['geckada_restore_original_options']['theme_roots'][$theme]??get_theme_root($theme)).$theme);
        if ($relative !== '') {
            $theme_paths[] = $relative;
        }
    }

    $excluded_paths = [];
    $roots = ['uploads' => $uploads['basedir'] ?? '', 'plugins' => WP_PLUGIN_DIR, 'themes' => ($GLOBALS['geckada_restore_original_options']['theme_root']??get_theme_root()), 'other_content' => WP_CONTENT_DIR];
    foreach (mozzy_assistance_backup_normalize_exclusions($settings['excluded_entries'] ?? []) as $category => $names) {
        $relative_root = mozzy_assistance_backup_root_relative_path($roots[$category]);
        if ($relative_root === '') { continue; }
        foreach ($names as $name) { $excluded_paths[] = $relative_root.'/'.$name; }
    }

    return [
        'excluded_paths' => $excluded_paths,
        'children' => ($settings['backup_preset'] ?? '') === 'custom' ? ($settings['children'] ?? null) : null,
        'uploads' => ($settings['uploads'] ?? 'yes') === 'yes',
        'plugins' => ($settings['plugins'] ?? 'yes') === 'yes',
        'plugin_scope' => ($settings['plugin_scope'] ?? 'all') === 'active' ? 'active' : 'all',
        'themes' => ($settings['themes'] ?? 'yes') === 'yes',
        'theme_scope' => ($settings['theme_scope'] ?? 'all') === 'active' ? 'active' : 'all',
        'wordpress_core' => ($settings['wordpress_core'] ?? 'yes') === 'yes',
        'other_content' => ($settings['other_content'] ?? 'yes') === 'yes',
        // WP_CONTENT_DIR is WordPress's canonical location and supports renamed or relocated content directories.
        'content_root' => mozzy_assistance_backup_root_relative_path(WP_CONTENT_DIR),
        'plugins_root' => mozzy_assistance_backup_root_relative_path(WP_PLUGIN_DIR),
        'themes_root' => mozzy_assistance_backup_root_relative_path($GLOBALS['geckada_restore_original_options']['theme_root']??get_theme_root()),
        'uploads_root' => mozzy_assistance_backup_root_relative_path($uploads['basedir'] ?? ''),
        'active_plugin_paths' => array_values(array_unique($plugin_paths)),
        'active_theme_paths' => array_values(array_unique($theme_paths)),
    ];
}

function mozzy_assistance_backup_path_matches_root($relative, $root)
{
    return $root !== '' && ($relative === $root || strpos($relative, trailingslashit($root)) === 0);
}

function mozzy_assistance_backup_active_path_allowed($relative, $active_paths, $is_directory)
{
    foreach ((array) $active_paths as $active_path) {
        if (mozzy_assistance_backup_path_matches_root($relative, $active_path)
            || ($is_directory && mozzy_assistance_backup_path_matches_root($active_path, $relative))) {
            return true;
        }
    }

    return false;
}

function mozzy_assistance_backup_child_path_allowed($category, $relative, $selection, $is_directory)
{
    if (! is_array($selection['children'] ?? null)) {
        return true;
    }
    $selected = (array) ($selection['children'][$category] ?? []);
    if ($selected === []) {
        return false;
    }
    if (in_array($category, ['plugins', 'themes'], true)) {
        $root = $selection[$category.'_root'] ?? '';
        $paths = array_map(function ($value) use ($root) { return $root.'/'.$value; }, $selected);
        return mozzy_assistance_backup_active_path_allowed($relative, $paths, $is_directory);
    }
    if ($category === 'uploads') {
        if ($is_directory) {
            return true;
        }
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        $groups = [
            'images' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'heic', 'heif'],
            'videos' => ['mp4', 'm4v', 'mov', 'avi', 'webm', 'mkv', 'wmv', 'mpeg', 'mpg', 'ogv', '3gp'],
            'audio' => ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'flac', 'aac', 'wma'],
            'documents' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'rtf', 'odt', 'ods', 'odp', 'epub'],
        ];
        $group = 'other';
        foreach ($groups as $key => $extensions) {
            if (in_array($extension, $extensions, true)) { $group = $key; break; }
        }
        return in_array($group, $selected, true);
    }
    if ($category === 'wordpress_core') {
        $first = explode('/', $relative)[0];
        $group = $first === 'wp-admin' ? 'admin' : ($first === 'wp-includes' ? 'includes' : 'root');
    } else {
        $path = ltrim(substr($relative, strlen($selection['content_root'] ?? '')), '/');
        $first = explode('/', $path)[0];
        $group = $first === 'mu-plugins' ? 'mu_plugins' : ($first === 'languages' ? 'languages' : 'other');
    }
    return in_array($group, $selected, true);
}

function mozzy_assistance_backup_database_table_group($table, $prefix, $base_prefix)
{
    if (in_array($table, [$base_prefix.'users', $base_prefix.'usermeta', $prefix.'users', $prefix.'usermeta'], true)) {
        return 'users';
    }
    foreach (['content' => ['posts', 'postmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'links'], 'comments' => ['comments', 'commentmeta'], 'settings' => ['options']] as $group => $suffixes) {
        foreach ($suffixes as $suffix) {
            if ($table === $prefix.$suffix) { return $group; }
        }
    }
    return 'plugin_data';
}

function mozzy_assistance_backup_scope_allows_path($relative, $selection, $is_directory = false)
{
    if (! is_array($selection) || $selection === []) {
        return true;
    }
    $relative = trim(wp_normalize_path((string) $relative), '/');
    if ($relative === '') {
        return true;
    }
    foreach ((array) ($selection['excluded_paths'] ?? []) as $excluded) {
        if (mozzy_assistance_backup_path_matches_root($relative, $excluded)) { return false; }
    }
    $content_root = $selection['content_root'] ?? '';
    if (! mozzy_assistance_backup_path_matches_root($relative, $content_root)) {
        return ! empty($selection['wordpress_core']) && mozzy_assistance_backup_child_path_allowed('wordpress_core', $relative, $selection, $is_directory);
    }
    if ($relative === $content_root) {
        return ! empty($selection['uploads']) || ! empty($selection['plugins']) || ! empty($selection['themes']) || ! empty($selection['other_content']);
    }
    if (mozzy_assistance_backup_path_matches_root($relative, $selection['plugins_root'] ?? '')) {
        if (empty($selection['plugins'])) {
            return false;
        }

        if (is_array($selection['children'] ?? null)) {
            return mozzy_assistance_backup_child_path_allowed('plugins', $relative, $selection, $is_directory);
        }
        return ($selection['plugin_scope'] ?? 'all') === 'all'
            || mozzy_assistance_backup_active_path_allowed($relative, $selection['active_plugin_paths'] ?? [], $is_directory);
    }
    if (mozzy_assistance_backup_path_matches_root($relative, $selection['themes_root'] ?? '')) {
        if (empty($selection['themes'])) {
            return false;
        }

        if (is_array($selection['children'] ?? null)) {
            return mozzy_assistance_backup_child_path_allowed('themes', $relative, $selection, $is_directory);
        }
        return ($selection['theme_scope'] ?? 'all') === 'all'
            || mozzy_assistance_backup_active_path_allowed($relative, $selection['active_theme_paths'] ?? [], $is_directory);
    }
    if (mozzy_assistance_backup_path_matches_root($relative, $selection['uploads_root'] ?? '')) {
        return ! empty($selection['uploads']) && mozzy_assistance_backup_child_path_allowed('uploads', $relative, $selection, $is_directory);
    }

    return ! empty($selection['other_content']) && mozzy_assistance_backup_child_path_allowed('other_content', $relative, $selection, $is_directory);
}

function mozzy_assistance_backup_run($context = [])
{
    $context = is_array($context) ? $context : [];
    if (function_exists('mozzy_assistance_restore_job') && mozzy_assistance_restore_job()) {
        return new WP_Error('mozzy_restore_running', 'A site restore is in progress. Wait for it to finish before starting another backup.');
    }
    if (function_exists('mozzy_assistance_recovery_job') && mozzy_assistance_recovery_job()) {
        return new WP_Error('mozzy_recovery_running', 'A remote backup recovery is in progress. Wait for it to finish before starting another backup.');
    }
    $protected_update = function_exists('mozzy_assistance_protected_update_job') ? mozzy_assistance_protected_update_job() : null;
    if ($protected_update && ($context['protected_update_job_id'] ?? '') !== ($protected_update['id'] ?? '')) {
        return new WP_Error('mozzy_update_running', 'A protected update workflow is in progress. Wait for it to finish before starting another backup.');
    }
    $existing = mozzy_assistance_backup_job();
    if ($existing) {
        mozzy_assistance_backup_job_schedule();

        return new WP_Error('mozzy_backup_locked', 'A backup is already running.');
    }
    if (! mozzy_assistance_backup_lock()) {
        return new WP_Error('mozzy_backup_locked', 'A backup is already running.');
    }

    $settings = mozzy_assistance_backup_settings();
    if (in_array($context['purpose'] ?? '', ['protected_update', 'pre_restore'], true)) {
        $settings = array_merge($settings, mozzy_assistance_backup_normalize_scope(['backup_preset' => 'full']));
    }
    $directory = mozzy_assistance_backup_prepare_directory();
    if (is_wp_error($directory)) {
        delete_option('mozzy_assistance_backup_lock');

        return $directory;
    }
    if (! mozzy_assistance_zip_available()) {
        delete_option('mozzy_assistance_backup_lock');

        return new WP_Error('mozzy_backup_zip', 'PHP ZIP or the WordPress PclZip fallback with zlib is required to create backups.');
    }
    if ($settings['database'] !== 'yes' && $settings['files'] !== 'yes') {
        delete_option('mozzy_assistance_backup_lock');

        return new WP_Error('mozzy_backup_empty', 'Select the database, site files, or both before running a backup.');
    }
    $encryption = $settings['encryption'] === 'yes';
    $keyring = function_exists('mozzy_assistance_encryption_keyring') ? mozzy_assistance_encryption_keyring() : ['current' => ''];
    if ($encryption && (! mozzy_assistance_encryption_available() || empty($keyring['current']) || is_wp_error(mozzy_assistance_encryption_key($keyring['current'])))) {
        delete_option('mozzy_assistance_backup_lock');

        return new WP_Error('mozzy_backup_encryption', 'Encrypted backup cannot start until PHP sodium is available and a recovery key is installed.');
    }

    global $wpdb;
    $id = wp_generate_password(20, false, false);
    $basename = 'mozzy-'.sanitize_title(wp_parse_url(home_url('/'), PHP_URL_HOST)).'-'.gmdate('Ymd-His').'-'.$id;
    $basename = substr(mozzy_assistance_set_name($id, time(), 'manifest'), 0, -4);
    $filename = $basename.($encryption ? '.mzb' : '.zip');
    $database_path = $directory.'/.database-'.$id.'.sql';
    $manifest_path = $directory.'/.files-'.$id.'.jsonl';
    // Database inventories must be read live; caching would make a backup incomplete.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $tables = $settings['database'] === 'yes' ? (array) $wpdb->get_results('SHOW FULL TABLES', ARRAY_N) : [];
    $tables = (array) apply_filters('mozzy_assistance_backup_database_tables', $tables, $context);
    if (($settings['backup_preset'] ?? '') === 'custom' && is_array($settings['children'] ?? null)) {
        $tables = array_values(array_filter($tables, function ($table) use ($settings, $wpdb) {
            $group = mozzy_assistance_backup_database_table_group($table[0], $wpdb->prefix, $wpdb->base_prefix);
            return in_array($group, $settings['children']['database'] ?? [], true);
        }));
    }

    usort($tables, function ($first, $second) {
        $first_is_view = isset($first[1]) && strtoupper($first[1]) === 'VIEW';
        $second_is_view = isset($second[1]) && strtoupper($second[1]) === 'VIEW';

        return $first_is_view === $second_is_view ? 0 : ($first_is_view ? 1 : -1);
    });

    if ($settings['database'] === 'yes' && file_put_contents($database_path, "-- Geckada resumable database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n") === false) {
        delete_option('mozzy_assistance_backup_lock');

        return new WP_Error('mozzy_backup_database', 'The resumable database export could not be started.');
    }
    if ($settings['files'] === 'yes' && file_put_contents($manifest_path, '') === false) {
        if (file_exists($database_path)) {
            wp_delete_file($database_path);
        }
        delete_option('mozzy_assistance_backup_lock');

        return new WP_Error('mozzy_backup_files', 'The resumable file inventory could not be started.');
    }

    $job = [
        'id' => $id,
        'phase' => $settings['database'] === 'yes' ? 'database' : ($settings['files'] === 'yes' ? 'scan' : 'archive'),
        'started_at' => time(),
        'updated_at' => time(),
        'attempts' => 0,
        'cancel_requested' => false,
        'context' => array_map('sanitize_text_field', $context),
        'settings' => array_merge(mozzy_assistance_backup_normalize_scope($settings), [
            'file_selection' => mozzy_assistance_backup_file_selection($settings),
        ]),
        'filename' => $filename,
        'zip_path' => $encryption ? $directory.'/.plaintext-'.$id.'.zip' : $directory.'/'.$filename,
        'encrypted_path' => $encryption ? $directory.'/'.$filename : '',
        'encryption' => $encryption ? 'yes' : 'no',
        'encryption_key_id' => $encryption ? sanitize_key($keyring['current']) : '',
        'database_path' => $database_path,
        'database_bytes' => $settings['database'] === 'yes' ? filesize($database_path) : 0,
        'manifest_path' => $manifest_path,
        'group_inventory' => true,
        'readable_names' => true,
        'manifest_bytes' => 0,
        'tables' => $tables,
        'table_index' => 0,
        'table_offset' => 0,
        'directory_queue' => $settings['files'] === 'yes' ? [wp_normalize_path(ABSPATH)] : [],
        'scan_directory' => '',
        'scan_skip' => 0,
        'files_discovered' => 0,
        'archive_format' => 2,
        'set_parts' => [],
        'set_db_offset' => 0,
        'keep_plaintext' => true,
        'archive_initialized' => false,
        'archive_offset' => 0,
        'files_archived' => 0,
    ];
    mozzy_assistance_backup_job_save($job);
    mozzy_assistance_backup_job_publish($job);
    mozzy_assistance_backup_job_schedule(1);

    return ['started' => true, 'job_id' => $id, 'filename' => $filename];
}

function mozzy_assistance_backup_database_step(&$job)
{
    global $wpdb;
    if (! isset($job['database_estimates'])) {
        // One metadata query per job, rather than COUNT(*) scans on every poll.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $table_status = (array) $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);
        $job['database_estimates'] = [];
        foreach ($table_status as $table_info) {
            $job['database_estimates'][$table_info['Name']] = max(1, (int) ($table_info['Rows'] ?? 1));
        }
    }
    $budget = mozzy_assistance_backup_batch_budget();
    $batch_size = max(100, min(2000, (int) apply_filters('mozzy_assistance_backup_database_batch_size', 500)));
    $batches = 0;
    $handle = fopen($job['database_path'], 'c+b');
    if (! is_resource($handle)) {
        throw new RuntimeException('The database export could not be resumed.');
    }
    if (! ftruncate($handle, (int) $job['database_bytes']) || fseek($handle, 0, SEEK_END) !== 0) {
        fclose($handle);
        throw new RuntimeException('The database export checkpoint could not be restored.');
    }

    while ($batches < 128 && $job['table_index'] < count($job['tables'])) {
        if ($batches > 0 && (! mozzy_assistance_backup_batch_has_capacity($budget) || mozzy_assistance_backup_cancel_requested($job))) {
            break;
        }
        $batches++;
        $table_data = $job['tables'][$job['table_index']];
        $table = isset($table_data[0]) ? $table_data[0] : '';
        $table_type = isset($table_data[1]) ? strtoupper($table_data[1]) : 'BASE TABLE';
        $safe_table = str_replace('`', '``', $table);

        if ((int) $job['table_offset'] === 0) {
            // The identifier comes exclusively from SHOW FULL TABLES and is backtick escaped above.
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
            $create_row = $wpdb->get_row('SHOW CREATE TABLE `'.$safe_table.'`', ARRAY_N);
            if (! is_array($create_row) || empty($create_row[1])) {
                fclose($handle);
                throw new RuntimeException('WordPress could not read the structure of '.$table.'.');
            }
            if ($table_type === 'VIEW') {
                $create_view = preg_replace('/DEFINER\s*=\s*`[^`]+`@`[^`]+`\s*/i', '', $create_row[1]);
                fwrite($handle, "DROP VIEW IF EXISTS `{$safe_table}`;\n{$create_view};\n\n");
                $job['table_index']++;
                continue;
            }
            fwrite($handle, "DROP TABLE IF EXISTS `{$safe_table}`;\n{$create_row[1]};\n");
        }

        $offset = (int) $job['table_offset'];
        // The identifier comes from SHOW FULL TABLES; limits are strictly cast integers above.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results("SELECT * FROM `{$safe_table}` LIMIT {$batch_size} OFFSET {$offset}", ARRAY_A);
        if (! is_array($rows)) {
            fclose($handle);
            throw new RuntimeException('WordPress could not export '.$table.'.');
        }
        foreach ($rows as $row) {
            $columns = array_map(function ($column) {
                return '`'.str_replace('`', '``', $column).'`';
            }, array_keys($row));
            $values = array_map('mozzy_assistance_backup_sql_value', array_values($row));
            fwrite($handle, "INSERT INTO `{$safe_table}` (".implode(',', $columns).') VALUES ('.implode(',', $values).");\n");
        }

        if (count($rows) < $batch_size) {
            fwrite($handle, "\n");
            $job['table_index']++;
            $job['table_offset'] = 0;
        } else {
            $job['table_offset'] = $offset + $batch_size;
        }
    }
    fflush($handle);
    $job['database_bytes'] = ftell($handle);
    fclose($handle);

    if ($job['table_index'] >= count($job['tables'])) {
        file_put_contents($job['database_path'], "SET FOREIGN_KEY_CHECKS=1;\n", FILE_APPEND);
        $job['phase'] = $job['settings']['files'] === 'yes' ? 'scan' : 'archive';
    }
}

function mozzy_assistance_backup_scan_step(&$job)
{
    $reuse_size = mozzy_assistance_backup_size_full_scope($job['settings'])
        && (! isset($job['size_buckets']) || ($job['size_folder_schema'] ?? 0) === 2);
    if ($reuse_size) {
        $size_choices = mozzy_assistance_backup_child_choices();
        if (! isset($job['size_buckets'])) {
            global $wpdb;
            $job['size_buckets'] = [];
            $job['size_folder_entries'] = [];
            $job['size_folder_schema'] = 2;
            // Live table metadata is needed for an accurate new size measurement; the completed estimate is cached separately.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $tables = $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);
            $job['size_partial'] = ! is_array($tables);
            foreach ((array) $tables as $table) {
                $group = mozzy_assistance_backup_database_table_group($table['Name'], $wpdb->prefix, $wpdb->base_prefix);
                $job['size_buckets']['database'][$group] = ($job['size_buckets']['database'][$group] ?? 0) + (int) ($table['Data_length'] ?? 0) + (int) ($table['Index_length'] ?? 0);
            }
        }
    }
    $budget = mozzy_assistance_backup_batch_budget();
    $limit = max(50, min(10000, (int) apply_filters('mozzy_assistance_backup_file_scan_batch_size', 10000)));
    $processed = 0;
    // Scan the administrator-selected whole WordPress installation, not this plugin directory.
    $root = wp_normalize_path(ABSPATH);
    $handle = fopen($job['manifest_path'], 'c+b');
    if (! is_resource($handle)) {
        throw new RuntimeException('The site-file inventory could not be resumed.');
    }
    if (! ftruncate($handle, (int) $job['manifest_bytes']) || fseek($handle, 0, SEEK_END) !== 0) {
        fclose($handle);
        throw new RuntimeException('The site-file inventory checkpoint could not be restored.');
    }

    while ($processed < $limit && ($processed === 0 || mozzy_assistance_backup_batch_has_capacity($budget))) {
        if (mozzy_assistance_backup_cancel_requested($job)) {
            break;
        }
        if ($job['scan_directory'] === '') {
            if ($job['directory_queue'] === []) {
                $job['phase'] = 'archive';
                break;
            }
            $job['scan_directory'] = array_shift($job['directory_queue']);
            $job['scan_skip'] = 0;
        }

        $directory = $job['scan_directory'];
        $entry_index = 0;
        $exhausted = true;
        try {
            $iterator = new DirectoryIterator($directory);
            foreach ($iterator as $entry) {
                if ($entry->isDot()) {
                    continue;
                }
                if ($entry_index++ < (int) $job['scan_skip']) {
                    continue;
                }

                $job['scan_skip']++;
                $processed++;
                $path = wp_normalize_path($entry->getPathname());
                $relative = ltrim(substr($path, strlen($root)), '/');
                if ($entry->isLink() || strpos($path, $root) !== 0 || mozzy_assistance_backup_path_excluded($path)) {
                    if ($processed >= $limit || ! mozzy_assistance_backup_batch_has_capacity($budget)) {
                        $exhausted = false;
                        break;
                    }
                    continue;
                }
                if ($entry->isDir()) {
                    if (mozzy_assistance_backup_scope_allows_path($relative, $job['settings']['file_selection'] ?? [], true)) {
                        $job['directory_queue'][] = $path;
                    }
                } elseif ($entry->isFile() && $entry->isReadable() && mozzy_assistance_backup_scope_allows_path($relative, $job['settings']['file_selection'] ?? [])) {
                    fwrite($handle, wp_json_encode($relative)."\n");
                    $job['files_discovered']++;
                    if ($reuse_size) {
                        [$category, $child] = mozzy_assistance_backup_size_bucket($relative, $job['settings']['file_selection'], $size_choices);
                        $job['size_buckets'][$category][$child] = ($job['size_buckets'][$category][$child] ?? 0) + $entry->getSize();
                        if (isset($job['size_folder_entries']) && in_array($category, ['uploads', 'plugins', 'themes', 'other_content'], true)) {
                            mozzy_assistance_backup_size_folder_entry($job['size_folder_entries'], $relative, $job['settings']['file_selection'], $category, $child, $entry->getSize());
                        }
                    }
                }
                if ($processed >= $limit || ! mozzy_assistance_backup_batch_has_capacity($budget)) {
                    $exhausted = false;
                    break;
                }
            }
        } catch (UnexpectedValueException $exception) {
            if ($reuse_size) { $job['size_partial'] = true; }
            $exhausted = true;
        }

        if ($exhausted) {
            $job['scan_directory'] = '';
            $job['scan_skip'] = 0;
        }
    }
    fflush($handle);
    $job['manifest_bytes'] = ftell($handle);
    fclose($handle);
    if ($reuse_size && $job['phase'] === 'archive') {
        mozzy_assistance_backup_size_store($job['size_buckets'], $job['size_partial'], $job['size_folder_entries'] ?? null);
    }
}

function mozzy_assistance_backup_archive_step(&$job)
{
    if (! empty($job['archive_format'])) { mozzy_assistance_set_build_step($job); return; }
    // Manifest paths are relative to the WordPress installation root captured above.
    $started = microtime(true);
    $budget = mozzy_assistance_backup_batch_budget();
    $limit = max(50, min(5000, (int) ($job['archive_batch_limit'] ?? 1000)));
    $bytes = 0;
    $root = wp_normalize_path(ABSPATH);
    $zip = mozzy_assistance_zip_archive();
    $flags = empty($job['archive_initialized']) ? (MOZZY_ZIP_CREATE | MOZZY_ZIP_OVERWRITE) : MOZZY_ZIP_CREATE;
    if ($zip->open($job['zip_path'], $flags) !== true) {
        throw new RuntimeException('The ZIP archive could not be opened for the next batch.');
    }

    $opened_at = microtime(true);
    if (empty($job['archive_initialized'])) {
        $manifest = [
            'created_at' => gmdate('c', $job['started_at']),
            'site_url' => home_url('/'),
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'connector_version' => defined('MOZZY_ASSISTANCE_VERSION') ? MOZZY_ASSISTANCE_VERSION : '',
            'database' => $job['settings']['database'] === 'yes',
            'files' => $job['settings']['files'] === 'yes',
            'backup_scope' => [
                'preset' => sanitize_key($job['settings']['backup_preset'] ?? 'full'),
                'children' => $job['settings']['children'] ?? null,
                'excluded_entries' => $job['settings']['excluded_entries'] ?? [],
                'uploads' => ($job['settings']['uploads'] ?? 'yes') === 'yes',
                'plugins' => ($job['settings']['plugins'] ?? 'yes') === 'yes' ? sanitize_key($job['settings']['plugin_scope'] ?? 'all') : false,
                'themes' => ($job['settings']['themes'] ?? 'yes') === 'yes' ? sanitize_key($job['settings']['theme_scope'] ?? 'all') : false,
                'wordpress_core' => ($job['settings']['wordpress_core'] ?? 'yes') === 'yes',
                'other_content' => ($job['settings']['other_content'] ?? 'yes') === 'yes',
            ],
            'background_job' => true,
            'purpose' => sanitize_key($job['context']['purpose'] ?? 'scheduled'),
        ];
        $zip->addFromString('mozzy-backup.json', wp_json_encode($manifest, JSON_PRETTY_PRINT));
        if ($job['settings']['database'] === 'yes' && ! $zip->addFile($job['database_path'], 'database.sql')) {
            $zip->close();
            throw new RuntimeException('The database export could not be added to the archive.');
        }
        if ($job['settings']['database'] === 'yes') {
            mozzy_assistance_backup_compress_entry($zip, $job['database_path'], 'database.sql');
        }
        $job['archive_initialized'] = true;
    }

    $complete = $job['settings']['files'] !== 'yes';
    if ($job['settings']['files'] === 'yes') {
        $handle = fopen($job['manifest_path'], 'rb');
        if (! is_resource($handle)) {
            $zip->close();
            throw new RuntimeException('The site-file inventory could not be read.');
        }
        fseek($handle, (int) $job['archive_offset']);
        $added = 0;
        $processed = 0;
        while ($processed < $limit && ($line = fgets($handle)) !== false) {
            $processed++;
            $relative = json_decode(trim($line), true);
            if (! is_string($relative) || $relative === '') {
                continue;
            }
            $path = wp_normalize_path($root.'/'.$relative);
            if (strpos($path, $root) !== 0 || mozzy_assistance_backup_path_excluded($path) || ! mozzy_assistance_backup_scope_allows_path($relative, $job['settings']['file_selection'] ?? []) || is_link($path) || ! is_file($path) || ! is_readable($path)) {
                continue;
            }
            if (! $zip->addFile($path, 'site/'.$relative)) {
                fclose($handle);
                $zip->close();
                throw new RuntimeException('A site file could not be added to the archive: '.$relative);
            }
            mozzy_assistance_backup_compress_entry($zip, $path, 'site/'.$relative);
            $added++;
            $job['files_archived']++;
            $bytes += (int) filesize($path);
            if ($bytes >= 32 * 1024 * 1024 || ! mozzy_assistance_backup_batch_has_capacity($budget) || ($processed % 100 === 0 && mozzy_assistance_backup_cancel_requested($job))) {
                break;
            }
        }
        $job['archive_offset'] = ftell($handle);
        $complete = feof($handle);
        fclose($handle);
    }

    $queued_at = microtime(true);
    if (! $zip->close()) {
        throw new RuntimeException('The ZIP archive batch could not be finalized.');
    }
    clearstatcache(true, $job['zip_path']);
    $job['last_archive_metrics'] = [
        'open_ms' => (int) round(1000 * ($opened_at - $started)),
        'queue_ms' => (int) round(1000 * ($queued_at - $opened_at)),
        'close_ms' => (int) round(1000 * (microtime(true) - $queued_at)),
        'source_bytes' => $bytes, 'archive_bytes' => (int) filesize($job['zip_path']),
    ];
    @chmod($job['zip_path'], 0600);
    $job['archive_batch_limit'] = mozzy_assistance_backup_archive_batch_limit($limit, microtime(true) - $started);

    if ($complete) {
        $job['phase'] = 'verify';
    }
}

function mozzy_assistance_backup_verify_step(&$job)
{
    $zip = mozzy_assistance_zip_archive();
    if ($zip->open($job['zip_path'], MOZZY_ZIP_CHECKCONS) !== true || $zip->locateName('mozzy-backup.json') === false) {
        throw new RuntimeException('The completed backup failed its integrity check.');
    }
    $zip->close();
    $job['sha256'] = hash_file('sha256', $job['zip_path']);
    if (! is_string($job['sha256'])) {
        throw new RuntimeException('The completed backup checksum could not be calculated.');
    }
    $job['plaintext_sha256'] = $job['sha256'];
    $job['phase'] = ($job['encryption'] ?? 'no') === 'yes' ? 'encrypt' : 'upload';
}

function mozzy_assistance_backup_upload_step(&$job)
{
    $archive_path = ($job['encryption'] ?? 'no') === 'yes' ? $job['encrypted_path'] : $job['zip_path'];
    $transfer_started = microtime(true);
    $uploads = mozzy_assistance_backup_upload_destinations($archive_path, array_merge($job['context'] ?? [], ['skip_destinations' => array_keys($job['set_errors'] ?? [])]));
    mozzy_assistance_backup_diagnostic($job, 'checkpoint', ['phase' => 'upload', 'work_seconds' => microtime(true) - $transfer_started, 'upload_seconds' => microtime(true) - $transfer_started]);
    $uploads['errors'] = array_merge($job['set_errors'] ?? [], $uploads['errors']);
    $drive = isset($uploads['results']['google_drive']) ? $uploads['results']['google_drive'] : null;
    $drive_error = isset($uploads['errors']['google_drive']) ? $uploads['errors']['google_drive'] : '';
    $destination_ids = [];
    foreach ($uploads['results'] as $key => $result) {
        $destination_ids[$key] = is_array($result) && isset($result['id']) ? sanitize_text_field($result['id']) : 'stored';
    }

    $history = (array) get_option('mozzy_assistance_backup_history', []);
    array_unshift($history, [
        'filename' => $job['filename'],
        'bytes' => filesize($archive_path) + array_sum(array_column($job['set_parts'] ?? [], 'bytes')),
        'parts' => $job['set_parts'] ?? [],
        'sha256' => $job['sha256'],
        'created_at' => time(),
        'duration_seconds' => max(0, time() - (int) $job['started_at']),
        'drive_id' => is_array($drive) && isset($drive['id']) ? sanitize_text_field($drive['id']) : '',
        'drive_error' => sanitize_text_field($drive_error),
        'destinations' => $destination_ids,
        'destination_errors' => array_map('sanitize_text_field', $uploads['errors']),
        'purpose' => sanitize_key($job['context']['purpose'] ?? 'manual'),
        'encrypted' => ($job['encryption'] ?? 'no') === 'yes',
        'encryption_key_id' => sanitize_key($job['encryption_key_id'] ?? ''),
        'plaintext_sha256' => sanitize_text_field($job['plaintext_sha256'] ?? ''),
    ]);
    update_option('mozzy_assistance_backup_history', array_slice($history, 0, 20), false);
    mozzy_assistance_backup_cleanup(array_keys($uploads['results']));

    $labels = [];
    $providers = (array) mozzy_assistance_backup_providers();
    foreach (array_keys($uploads['results']) as $key) {
        $labels[] = isset($providers[$key]['label']) ? $providers[$key]['label'] : $key;
    }
    $job['destination_labels'] = $labels;
    $job['destination_errors'] = array_values($uploads['errors']);
    $message = $uploads['errors'] !== []
        ? 'Backup saved locally; remote destination errors: '.implode(' ', $uploads['errors'])
        : ($labels !== [] ? 'Backup verified and saved locally and to '.implode(', ', $labels).'.' : 'Backup verified and saved locally.');
    mozzy_assistance_backup_job_end($job, $uploads['errors'] === [] ? 'success' : 'warning', $message, false);
}

function mozzy_assistance_backup_process()
{
    // An OS lock also releases on a PHP crash; cron and browser workers cannot
    // write the same archive checkpoint concurrently.
    $handle = fopen(mozzy_assistance_backup_directory().'/.worker.lock', 'c');
    if (! is_resource($handle)) {
        return;
    }
    if (! flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return;
    }
    try {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('mozzy_assistance_backup_job', 'options');
        }
        // Commit every step, but use the remaining request budget instead of
        // waiting for another HTTP/cron dispatch after tiny completed steps.
        $execution = (int) ini_get('max_execution_time');
        $deadline = microtime(true) + ($execution > 0 ? max(2, min(12, $execution / 4)) : 12);
        for ($step = 0; $step < 100 && microtime(true) < $deadline; $step++) {
            $before = mozzy_assistance_backup_job();
            if (! $before) { break; }
            mozzy_assistance_backup_process_locked($step > 0);
            $after = mozzy_assistance_backup_job();
            if (! $after || ! empty($after['last_error']) || mozzy_assistance_backup_checkpoint($before) === mozzy_assistance_backup_checkpoint($after)) { break; }
        }
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function mozzy_assistance_backup_process_locked($continue = false)
{
    // A partial options restore can temporarily expose an archived backup job.
    if (function_exists('mozzy_assistance_restore_job') && mozzy_assistance_restore_job()) {
        return;
    }

    $job = mozzy_assistance_backup_job();
    if (! $job) {
        return;
    }
    if (! mozzy_assistance_backup_cancel_requested($job) && (int) ($job['next_batch_at'] ?? 0) > time() && ! ($continue && empty($job['last_error']))) {
        return;
    }
    if (mozzy_assistance_backup_cancel_requested($job)) {
        mozzy_assistance_backup_job_end($job, 'cancelled', 'The background backup was cancelled and its temporary files were removed.', true);

        return;
    }

    ignore_user_abort(true);
    // Respect the host's configured execution limit; each step remains bounded.
    update_option('mozzy_assistance_backup_lock', ['started' => $job['started_at'], 'expires' => time() + 6 * HOUR_IN_SECONDS], false);

    if (! mozzy_assistance_backup_worker_begin($job)) { return; }
    $checkpoint = $job;
    $batch_started = microtime(true);
    unset($job['last_transfer_seconds']);
    try {
        if ($job['phase'] === 'database') {
            mozzy_assistance_backup_database_step($job);
        } elseif ($job['phase'] === 'scan') {
            mozzy_assistance_backup_scan_step($job);
        } elseif ($job['phase'] === 'archive') {
            mozzy_assistance_backup_archive_step($job);
        } elseif ($job['phase'] === 'verify') {
            mozzy_assistance_backup_verify_step($job);
        } elseif ($job['phase'] === 'encrypt') {
            mozzy_assistance_archive_encrypt_step($job);
        } elseif ($job['phase'] === 'upload') {
            mozzy_assistance_backup_upload_step($job);

            return;
        } else {
            throw new RuntimeException('The background backup entered an unknown stage.');
        }

        if (mozzy_assistance_backup_cancel_requested($job)) {
            mozzy_assistance_backup_job_end($job, 'cancelled', 'Backup cancelled. Temporary files were removed.', true);
            return;
        }
        $job['worker_started_at'] = 0;
        $job['last_error'] = '';
        $changed = mozzy_assistance_backup_checkpoint($job) !== $checkpoint['checkpoint_key'];
        $job['last_batch_seconds'] = round(microtime(true) - $batch_started, 3);
        mozzy_assistance_backup_diagnostic($job, 'checkpoint', [
            'upload_seconds' => $job['last_transfer_seconds'] ?? 0,
            'work_seconds' => $job['last_batch_seconds'], 'peak_memory_bytes' => memory_get_peak_usage(true),
            'phase' => $checkpoint['phase'],
            'archive' => $checkpoint['phase'] === 'archive' && (! isset($job['set_parts']) || (! isset($checkpoint['set_pending']) && isset($job['set_pending']))) ? ($job['last_archive_metrics'] ?? null) : null, 'advanced' => $changed,
        ]);
        $job['next_batch_at'] = time() + 1;
        mozzy_assistance_backup_job_save($job, $changed);
        mozzy_assistance_backup_job_publish($job);
        mozzy_assistance_backup_job_schedule();
    } catch (Throwable $exception) {
        if (mozzy_assistance_backup_cancel_requested($job)) {
            mozzy_assistance_backup_job_end($job, 'cancelled', 'Backup cancelled. Temporary files were removed.', true);
            return;
        }
        $job = $checkpoint;
        mozzy_assistance_backup_worker_failed($job, $exception->getMessage());
    }
}

function mozzy_assistance_backup_recover_stalled_job()
{
    $job = mozzy_assistance_backup_job();
    if ($job && (int) ($job['updated_at'] ?? 0) < time() - 120 && ! wp_next_scheduled('mozzy_assistance_backup_process')) {
        mozzy_assistance_backup_job_schedule(1);
    }
}

add_action('mozzy_assistance_backup_process', 'mozzy_assistance_backup_process');
add_action('init', 'mozzy_assistance_backup_recover_stalled_job');

// Read-only polling: never execute archive work in an admin status request.
add_action('wp_ajax_mozzy_assistance_backup_progress', function () {
    if (! current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'You cannot view backup progress.'], 403);
        return;
    }
    check_ajax_referer('mozzy_assistance_backup_progress', 'nonce');
    $job = mozzy_assistance_backup_job();
    $status = (array) get_option('mozzy_assistance_backup_status', []);
    wp_send_json_success([
        'files_discovered' => (int) ($job['files_discovered'] ?? 0),
        'last_progress_at' => (int) ($job['updated_at'] ?? ($status['updated_at'] ?? 0)),
        'cancel_requested' => $job && mozzy_assistance_backup_cancel_requested($job),
        'resume_needed' => $job && (int) ($job['next_batch_at'] ?? 0) <= time(),
        'feedback' => mozzy_assistance_backup_feedback($job, $status),
        'worker_state' => mozzy_assistance_backup_worker_state($job, $job ? mozzy_assistance_backup_worker_active() : false),
        'last_batch_seconds' => (float) ($job['last_batch_seconds'] ?? 0),
        'last_archive_metrics' => $job['last_archive_metrics'] ?? null,
        'archive_restarts' => (int) ($job['archive_restarts'] ?? 0),
        'running' => (bool) $job,
        'state' => $job ? 'running' : ($status['state'] ?? 'ready'),
        'phase' => $job ? ($job['phase'] ?? 'preparing') : '',
        'progress' => $job ? mozzy_assistance_backup_job_progress($job) : max(0, min(100, (int) ($status['progress'] ?? 0))),
        'message' => (string) ($status['message'] ?? 'No backup has run yet.'),
    ]);
});

// Authenticated browser fallback when scheduled batches are not being dispatched.
add_action('wp_ajax_mozzy_assistance_backup_resume_batch', function () {
    if (! current_user_can('manage_options')) {
        wp_send_json_error([], 403);
        return;
    }
    check_ajax_referer('mozzy_assistance_backup_progress', 'nonce');
    $job = mozzy_assistance_backup_job();
    if ($job && (int) ($job['next_batch_at'] ?? 0) <= time()) {
        mozzy_assistance_backup_process();
    }
    wp_send_json_success();
});

add_action('wp_ajax_mozzy_assistance_backup_cancel', function () {
    if (! current_user_can('manage_options')) {
        wp_send_json_error([], 403);
        return;
    }
    check_ajax_referer('mozzy_assistance_backup_progress', 'nonce');
    mozzy_assistance_backup_request_cancel();
    wp_send_json_success();
});

/** Last completed estimate survives refresh expiry; only relative content names and sizes are stored. */
function mozzy_assistance_backup_size_cached()
{
    $cache = get_option('mozzy_assistance_backup_size_last', null);
    if (! is_array($cache)) { $cache = get_transient('mozzy_assistance_backup_size_cache'); }
    return is_array($cache) && isset($cache['buckets'], $cache['measured_at']) ? $cache : null;
}

function mozzy_assistance_backup_size_store($buckets, $partial = false, $folder_entries = null)
{
    $cache = ['buckets' => $buckets, 'partial' => $partial, 'measured_at' => time(), 'folder_entries' => $folder_entries, 'folder_schema' => 2];
    update_option('mozzy_assistance_backup_size_last', $cache, false);
    set_transient('mozzy_assistance_backup_size_cache', $cache, 15 * MINUTE_IN_SECONDS);
    delete_transient('mozzy_assistance_backup_size_scan');
    return $cache;
}

function mozzy_assistance_backup_size_full_scope($settings)
{
    $selection = $settings['file_selection'] ?? [];
    if (($settings['database'] ?? '') !== 'yes' || ! $selection || ! empty($selection['excluded_paths']) || is_array($selection['children'] ?? null)) { return false; }
    foreach (['uploads', 'plugins', 'themes', 'wordpress_core', 'other_content'] as $category) {
        if (empty($selection[$category])) { return false; }
    }
    return ($selection['plugin_scope'] ?? '') === 'all' && ($selection['theme_scope'] ?? '') === 'all';
}

/** Cached source-size inventory; never reads file contents or exports database rows. */
function mozzy_assistance_backup_size_bucket($relative, $selection, $choices)
{
    $category = 'wordpress_core';
    if (mozzy_assistance_backup_path_matches_root($relative, $selection['content_root'])) {
        $category = 'other_content';
        foreach (['plugins', 'themes', 'uploads'] as $candidate) {
            if (mozzy_assistance_backup_path_matches_root($relative, $selection[$candidate.'_root'])) {
                $category = $candidate;
                break;
            }
        }
    }
    if (in_array($category, ['plugins', 'themes'], true)) {
        $child = explode('/', ltrim(substr($relative, strlen($selection[$category.'_root'])), '/'))[0];
        return [$category, $child];
    }
    foreach (array_keys($choices[$category] ?? []) as $child) {
        $test = $selection;
        $test['children'] = [$category => [$child]];
        if (mozzy_assistance_backup_child_path_allowed($category, $relative, $test, false)) {
            return [$category, $child];
        }
    }
    return [$category, 'other'];
}

/** Group each category folder recursively; keep loose files individually visible. */
function mozzy_assistance_backup_size_folder_entry(&$entries, $relative, $selection, $category, $child, $bytes)
{
    $root = $category === 'other_content' ? $selection['content_root'] : $selection[$category.'_root'];
    $path = ltrim(substr($relative, strlen($root)), '/');
    $parts = explode('/', $path);
    if (count($parts) === 1) {
        $entries[$category][$child][$path] = ($entries[$category][$child][$path] ?? 0) + $bytes;
        return;
    }
    array_pop($parts);
    $directory = '';
    foreach ($parts as $part) {
        $directory .= $part.'/';
        $entries[$category][$child][$directory] = ($entries[$category][$child][$directory] ?? 0) + $bytes;
    }
}

/** Refresh is scheduled by changes, never by a browser reload. */
function mozzy_assistance_backup_size_schedule($delay = 5)
{
    if (! wp_next_scheduled('mozzy_assistance_backup_size_refresh')) {
        wp_schedule_single_event(time() + $delay, 'mozzy_assistance_backup_size_refresh');
    }
}

function mozzy_assistance_backup_size_dirty()
{
    // A generation token preserves changes arriving during an in-flight scan.
    update_option('mozzy_assistance_backup_size_dirty', wp_generate_password(16, false, false), false);
    mozzy_assistance_backup_size_schedule();
}

function mozzy_assistance_backup_size_refresh()
{
    $cached = mozzy_assistance_backup_size_cached();
    if ($cached && is_array($cached['folder_entries'] ?? null) && ($cached['folder_schema'] ?? 0) === 2 && ! get_option('mozzy_assistance_backup_size_dirty', '') && time() - (int) $cached['measured_at'] < DAY_IN_SECONDS) { return; }
    if (mozzy_assistance_backup_job() || mozzy_assistance_restore_job()) { mozzy_assistance_backup_size_schedule(60); return; }
    $lock = fopen(get_temp_dir().'mozzy-size-'.md5(ABSPATH).'.lock', 'c');
    if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) { fclose($lock); }
        return;
    }
    $result = ['complete' => false];
    try {
        $state = get_transient('mozzy_assistance_backup_size_scan');
        if (! is_array($state) || ($state['folder_schema'] ?? 0) !== 2) {
            global $wpdb;
            $state = ['queue' => [wp_normalize_path(ABSPATH)], 'directory' => '', 'offset' => 0, 'buckets' => [], 'folder_entries' => [], 'folder_schema' => 2, 'partial' => false, 'generation' => get_option('mozzy_assistance_backup_size_dirty', '')];
            // Table metadata is an estimate, including indexes, not the SQL export size.
            // Live table metadata is needed for an accurate new size measurement; the completed estimate is cached separately.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $tables = $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);
            if (! is_array($tables)) { $state['partial'] = true; }
            foreach ((array) $tables as $table) {
                $group = mozzy_assistance_backup_database_table_group($table['Name'], $wpdb->prefix, $wpdb->base_prefix);
                $state['buckets']['database'][$group] = ($state['buckets']['database'][$group] ?? 0) + (int) ($table['Data_length'] ?? 0) + (int) ($table['Index_length'] ?? 0);
            }
        }
        $selection = mozzy_assistance_backup_file_selection([]);
        $choices = mozzy_assistance_backup_child_choices();
        $root = wp_normalize_path(ABSPATH);
        $deadline = microtime(true) + 2;
        $processed = 0;
        while ($processed < 20000 && microtime(true) < $deadline) {
            if ($state['directory'] === '') {
                if ($state['queue'] === []) { break; }
                $state['directory'] = array_shift($state['queue']);
                $state['offset'] = 0;
            }
            $exhausted = true;
            try {
                $iterator = new DirectoryIterator($state['directory']);
                $iterator->seek($state['offset']);
                while ($iterator->valid()) {
                    if ($processed >= 20000 || microtime(true) >= $deadline) { $exhausted = false; break; }
                    $entry = $iterator->current();
                    $state['offset']++;
                    $processed++;
                    $path = wp_normalize_path($entry->getPathname());
                    if (! $entry->isDot() && ! $entry->isLink() && strpos($path, $root) === 0 && ! mozzy_assistance_backup_path_excluded($path)) {
                        if ($entry->isDir()) {
                            $state['queue'][] = $path;
                        } elseif ($entry->isFile() && $entry->isReadable()) {
                            $relative = ltrim(substr($path, strlen($root)), '/');
                            [$category, $child] = mozzy_assistance_backup_size_bucket($relative, $selection, $choices);
                            $state['buckets'][$category][$child] = ($state['buckets'][$category][$child] ?? 0) + $entry->getSize();
                            if (in_array($category, ['uploads', 'plugins', 'themes', 'other_content'], true)) {
                                mozzy_assistance_backup_size_folder_entry($state['folder_entries'], $relative, $selection, $category, $child, $entry->getSize());
                            }
                        }
                    }
                    $iterator->next();
                }
            } catch (RuntimeException $exception) { $state['partial'] = true; }
            if ($exhausted) { $state['directory'] = ''; }
        }
        if ($state['directory'] === '' && $state['queue'] === []) {
            $cache = mozzy_assistance_backup_size_store($state['buckets'], $state['partial'], $state['folder_entries']);
            if (($state['generation'] ?? '') === get_option('mozzy_assistance_backup_size_dirty', '')) {
                delete_option('mozzy_assistance_backup_size_dirty');
            }
            $result = ['complete' => true] + $cache;
        } else {
            set_transient('mozzy_assistance_backup_size_scan', $state, DAY_IN_SECONDS);
            $result += $cached ?: ['buckets' => $state['buckets'], 'folder_entries' => $state['folder_entries'], 'partial' => true, 'measured_at' => 0];
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    if (empty($result['complete']) || get_option('mozzy_assistance_backup_size_dirty', '')) { mozzy_assistance_backup_size_schedule(); }
}
add_action('mozzy_assistance_backup_size_refresh', 'mozzy_assistance_backup_size_refresh');
foreach (['save_post', 'deleted_post', 'add_attachment', 'edit_attachment', 'delete_attachment', 'upgrader_process_complete', 'deleted_plugin', 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'deleted_theme'] as $mozzy_backup_change_hook) {
    add_action($mozzy_backup_change_hook, 'mozzy_assistance_backup_size_dirty');
}
add_filter('wp_update_attachment_metadata', function ($metadata) {
    mozzy_assistance_backup_size_dirty();
    return $metadata;
});
// Daily reconciliation also catches filesystem changes outside WordPress.
add_action('init', function () {
    $cached = mozzy_assistance_backup_size_cached();
    if (! $cached || ! is_array($cached['folder_entries'] ?? null) || ($cached['folder_schema'] ?? 0) !== 2 || get_option('mozzy_assistance_backup_size_dirty', '') || time() - (int) $cached['measured_at'] >= DAY_IN_SECONDS) {
        mozzy_assistance_backup_size_schedule();
    }
});
add_action('wp_ajax_mozzy_assistance_backup_size', function () {
    if (! current_user_can('manage_options')) { wp_send_json_error(['message' => 'Not allowed.'], 403); }
    check_ajax_referer('mozzy_assistance_backup_size', 'nonce');
    $cached = mozzy_assistance_backup_size_cached();
    $dirty = ! $cached || ! is_array($cached['folder_entries'] ?? null) || ($cached['folder_schema'] ?? 0) !== 2 || (bool) get_option('mozzy_assistance_backup_size_dirty', '') || time() - (int) $cached['measured_at'] >= DAY_IN_SECONDS;
    if ($dirty) { mozzy_assistance_backup_size_schedule(); }
    $state = get_transient('mozzy_assistance_backup_size_scan');
    wp_send_json_success(['complete' => ! $dirty, 'paused' => $dirty && (mozzy_assistance_backup_job() || mozzy_assistance_restore_job())] + ($cached ?: ['buckets' => $state['buckets'] ?? [], 'folder_entries' => $state['folder_entries'] ?? null, 'partial' => true, 'measured_at' => 0]));
});

add_action('admin_post_mozzy_assistance_backup_diagnostics', function () {
    if (! current_user_can('manage_options')) { wp_die('Not allowed.', '', ['response' => 403]); }
    check_admin_referer('mozzy_assistance_backup_diagnostics');
    $report = get_option('mozzy_assistance_backup_diagnostics', []);
    $events = $report['events'] ?? [];
    $last = $events ? end($events) : [];
    $report['exported_at'] = time();
    $report['report_updated_at'] = (int) ($last['at'] ?? $report['started_at'] ?? 0);
    $report['export_note'] = 'Snapshot of the latest saved backup report. Exporting does not run a new backup or diagnostic check.';
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="mozzy-backup-diagnostics-'.sanitize_file_name($report['job_id'] ?? 'none').'-'.gmdate('Ymd-His').'.json"');
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, not HTML.
    echo wp_json_encode($report, JSON_PRETTY_PRINT);
    exit;
});
