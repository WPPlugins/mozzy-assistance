<?php
/**
 * Resumable background job runner for Mozzy Assistance backups.
 */
defined('ABSPATH') || exit;

// Native streams are required to build multi-gigabyte archives incrementally.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_chmod
// Exception messages are internal job failures and are escaped when rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

function mozzy_assistance_backup_job()
{
    $job = get_option('mozzy_assistance_backup_job', null);

    return is_array($job) && ! empty($job['id']) ? $job : null;
}

function mozzy_assistance_backup_job_save($job)
{
    $job['updated_at'] = time();
    update_option('mozzy_assistance_backup_job', $job, false);
}

function mozzy_assistance_backup_job_schedule($delay = 5)
{
    if (! wp_next_scheduled('mozzy_assistance_backup_process')) {
        wp_schedule_single_event(time() + max(1, (int) $delay), 'mozzy_assistance_backup_process');
    }
}

function mozzy_assistance_backup_job_progress($job)
{
    $phase = isset($job['phase']) ? $job['phase'] : 'preparing';
    if ($phase === 'database') {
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
        return 'Exporting database table '.min(count((array) $job['tables']), ((int) $job['table_index']) + 1).' of '.count((array) $job['tables']).'…';
    }
    if ($phase === 'scan') {
        return 'Discovering site files… '.number_format_i18n((int) ($job['files_discovered'] ?? 0)).' found.';
    }
    if ($phase === 'archive') {
        return 'Adding files to the ZIP archive… '.number_format_i18n((int) ($job['files_archived'] ?? 0)).' complete.';
    }
    if ($phase === 'verify') {
        return 'Verifying the completed archive and calculating its checksum…';
    }
    if ($phase === 'encrypt') {
        return 'Encrypting and authenticating the verified archive in resumable chunks…';
    }
    if ($phase === 'upload') {
        return 'Uploading the verified backup to connected remote storage…';
    }

    return 'Preparing the background backup…';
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
    $directory = realpath(mozzy_assistance_backup_directory());
    if ($directory === false) {
        return;
    }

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
    mozzy_assistance_backup_job_cleanup_files($job, $remove_archive);
    delete_option('mozzy_assistance_backup_job');
    delete_option('mozzy_assistance_backup_lock');
    wp_clear_scheduled_hook('mozzy_assistance_backup_process');
    mozzy_assistance_backup_status($state, $message, [
        'job_id' => $job['id'],
        'progress' => in_array($state, ['success', 'warning'], true) ? 100 : mozzy_assistance_backup_job_progress($job),
        'filename' => isset($job['filename']) ? $job['filename'] : '',
        'bytes' => ! empty($job['filename']) && file_exists(mozzy_assistance_backup_directory().'/'.$job['filename'])
            ? filesize(mozzy_assistance_backup_directory().'/'.$job['filename'])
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
    $active_plugins = array_values((array) get_option('active_plugins', []));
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
    foreach (array_unique(array_filter([get_stylesheet(), get_template()])) as $theme) {
        $relative = mozzy_assistance_backup_root_relative_path(trailingslashit(get_theme_root($theme)).$theme);
        if ($relative !== '') {
            $theme_paths[] = $relative;
        }
    }

    return [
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
        'themes_root' => mozzy_assistance_backup_root_relative_path(get_theme_root()),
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

function mozzy_assistance_backup_scope_allows_path($relative, $selection, $is_directory = false)
{
    if (! is_array($selection) || $selection === []) {
        return true;
    }
    $relative = trim(wp_normalize_path((string) $relative), '/');
    if ($relative === '') {
        return true;
    }
    $content_root = $selection['content_root'] ?? '';
    if (! mozzy_assistance_backup_path_matches_root($relative, $content_root)) {
        return ! empty($selection['wordpress_core']);
    }
    if ($relative === $content_root) {
        return ! empty($selection['uploads']) || ! empty($selection['plugins']) || ! empty($selection['themes']) || ! empty($selection['other_content']);
    }
    if (mozzy_assistance_backup_path_matches_root($relative, $selection['plugins_root'] ?? '')) {
        if (empty($selection['plugins'])) {
            return false;
        }

        return ($selection['plugin_scope'] ?? 'all') === 'all'
            || mozzy_assistance_backup_active_path_allowed($relative, $selection['active_plugin_paths'] ?? [], $is_directory);
    }
    if (mozzy_assistance_backup_path_matches_root($relative, $selection['themes_root'] ?? '')) {
        if (empty($selection['themes'])) {
            return false;
        }

        return ($selection['theme_scope'] ?? 'all') === 'all'
            || mozzy_assistance_backup_active_path_allowed($relative, $selection['active_theme_paths'] ?? [], $is_directory);
    }
    if (mozzy_assistance_backup_path_matches_root($relative, $selection['uploads_root'] ?? '')) {
        return ! empty($selection['uploads']);
    }

    return ! empty($selection['other_content']);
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
    if (! class_exists('ZipArchive')) {
        delete_option('mozzy_assistance_backup_lock');

        return new WP_Error('mozzy_backup_zip', 'The PHP Zip extension is required to create backups.');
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
    $filename = $basename.($encryption ? '.mzb' : '.zip');
    $database_path = $directory.'/.database-'.$id.'.sql';
    $manifest_path = $directory.'/.files-'.$id.'.jsonl';
    // Database inventories must be read live; caching would make a backup incomplete.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $tables = $settings['database'] === 'yes' ? (array) $wpdb->get_results('SHOW FULL TABLES', ARRAY_N) : [];
    usort($tables, function ($first, $second) {
        $first_is_view = isset($first[1]) && strtoupper($first[1]) === 'VIEW';
        $second_is_view = isset($second[1]) && strtoupper($second[1]) === 'VIEW';

        return $first_is_view === $second_is_view ? 0 : ($first_is_view ? 1 : -1);
    });

    if ($settings['database'] === 'yes' && file_put_contents($database_path, "-- Mozzy Assistance resumable database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n") === false) {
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
        'manifest_bytes' => 0,
        'tables' => $tables,
        'table_index' => 0,
        'table_offset' => 0,
        'directory_queue' => $settings['files'] === 'yes' ? [wp_normalize_path(ABSPATH)] : [],
        'scan_directory' => '',
        'scan_skip' => 0,
        'files_discovered' => 0,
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
    $batch_size = max(100, (int) apply_filters('mozzy_assistance_backup_database_batch_size', 500));
    $batches = 0;
    $handle = fopen($job['database_path'], 'c+b');
    if (! is_resource($handle)) {
        throw new RuntimeException('The database export could not be resumed.');
    }
    if (! ftruncate($handle, (int) $job['database_bytes']) || fseek($handle, 0, SEEK_END) !== 0) {
        fclose($handle);
        throw new RuntimeException('The database export checkpoint could not be restored.');
    }

    while ($batches < 4 && $job['table_index'] < count($job['tables'])) {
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

        $batches++;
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
    $limit = max(50, (int) apply_filters('mozzy_assistance_backup_file_scan_batch_size', 300));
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

    while ($processed < $limit) {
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
                    if ($processed >= $limit) {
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
                }
                if ($processed >= $limit) {
                    $exhausted = false;
                    break;
                }
            }
        } catch (UnexpectedValueException $exception) {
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
}

function mozzy_assistance_backup_archive_step(&$job)
{
    // Manifest paths are relative to the WordPress installation root captured above.
    $root = wp_normalize_path(ABSPATH);
    $zip = new ZipArchive;
    $flags = empty($job['archive_initialized']) ? (ZipArchive::CREATE | ZipArchive::OVERWRITE) : ZipArchive::CREATE;
    if ($zip->open($job['zip_path'], $flags) !== true) {
        throw new RuntimeException('The ZIP archive could not be opened for the next batch.');
    }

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
        while ($processed < 150 && ($line = fgets($handle)) !== false) {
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
            $added++;
            $job['files_archived']++;
        }
        $job['archive_offset'] = ftell($handle);
        $complete = feof($handle);
        fclose($handle);
    }

    if (! $zip->close()) {
        throw new RuntimeException('The ZIP archive batch could not be finalized.');
    }
    @chmod($job['zip_path'], 0600);

    if ($complete) {
        $job['phase'] = 'verify';
    }
}

function mozzy_assistance_backup_verify_step(&$job)
{
    $zip = new ZipArchive;
    if ($zip->open($job['zip_path'], ZipArchive::CHECKCONS) !== true || $zip->locateName('mozzy-backup.json') === false) {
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
    $uploads = mozzy_assistance_backup_upload_destinations($archive_path);
    $drive = isset($uploads['results']['google_drive']) ? $uploads['results']['google_drive'] : null;
    $drive_error = isset($uploads['errors']['google_drive']) ? $uploads['errors']['google_drive'] : '';
    $destination_ids = [];
    foreach ($uploads['results'] as $key => $result) {
        $destination_ids[$key] = is_array($result) && isset($result['id']) ? sanitize_text_field($result['id']) : 'stored';
    }

    $history = (array) get_option('mozzy_assistance_backup_history', []);
    array_unshift($history, [
        'filename' => $job['filename'],
        'bytes' => filesize($archive_path),
        'sha256' => $job['sha256'],
        'created_at' => time(),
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
    $job = mozzy_assistance_backup_job();
    if (! $job) {
        return;
    }
    if (! empty($job['cancel_requested'])) {
        mozzy_assistance_backup_job_end($job, 'cancelled', 'The background backup was cancelled and its temporary files were removed.', true);

        return;
    }

    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        // The resumable worker limits itself to one short batch below.
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        @set_time_limit(25);
    }
    update_option('mozzy_assistance_backup_lock', ['started' => $job['started_at'], 'expires' => time() + 6 * HOUR_IN_SECONDS], false);

    $checkpoint = $job;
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

        $job['attempts'] = 0;
        mozzy_assistance_backup_job_save($job);
        mozzy_assistance_backup_job_publish($job);
        mozzy_assistance_backup_job_schedule();
    } catch (Exception $exception) {
        $job = $checkpoint;
        if (in_array($job['phase'], ['archive', 'verify'], true)) {
            if (file_exists($job['zip_path'])) {
                wp_delete_file($job['zip_path']);
            }
            $job['phase'] = 'archive';
            $job['archive_initialized'] = false;
            $job['archive_offset'] = 0;
            $job['files_archived'] = 0;
        }
        $job['attempts'] = ((int) ($job['attempts'] ?? 0)) + 1;
        $job['last_error'] = sanitize_text_field($exception->getMessage());
        if ($job['attempts'] >= 3) {
            mozzy_assistance_backup_job_end($job, 'error', 'Background backup failed after three attempts: '.$exception->getMessage(), true);

            return;
        }
        mozzy_assistance_backup_job_save($job);
        mozzy_assistance_backup_status('retrying', 'Backup step failed and will retry automatically: '.$exception->getMessage(), [
            'job_id' => $job['id'],
            'phase' => $job['phase'],
            'progress' => mozzy_assistance_backup_job_progress($job),
            'attempt' => $job['attempts'],
        ]);
        mozzy_assistance_backup_job_schedule(60);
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
