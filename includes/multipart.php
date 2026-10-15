<?php
/** Version 2 backup sets: immutable bounded ZIP parts and a small manifest archive. */
defined('ABSPATH') || exit;
require_once __DIR__.'/zip.php';

// Resumable ZIP segments require seekable local streams and partial writes;
// WP_Filesystem only exposes whole-file reads/writes. Restrict these exceptions
// to the stream operations used by the checkpointed backup/restore engine.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// Private staging files require explicit local permissions, independent of FTP transports.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chmod


function mozzy_assistance_set_is_part($name)
{
    return mozzy_assistance_set_named_part($name) || (bool) preg_match('/^(?:mozzy|geckada)-part-[A-Za-z0-9]{20}-(database|core|plugins|themes|uploads|other)-[0-9]+\.(zip|mzb)$/D', basename($name));
}

function mozzy_assistance_set_named_part($name)
{
    return (bool) preg_match('/^[a-z0-9-]+-wp-(database|core|plugins|themes|uploads|other)-[0-9]{2}-[A-Za-z]{3}-[0-9]{4}-[0-9]{6}UTC-(?:mozzy|geckada)-backup-[A-Za-z0-9]{20}(?:-part-[0-9]+)?\.(zip|mzb)$/D', $name);
}

function mozzy_assistance_set_safe_name($name)
{
    return is_string($name) && basename($name) === $name && (mozzy_assistance_set_named_part($name) || preg_match('/^[a-z0-9-]+-wp-manifest-[0-9]{2}-[A-Za-z]{3}-[0-9]{4}-[0-9]{6}UTC-(?:mozzy|geckada)-backup-[A-Za-z0-9]{20}\.(zip|mzb)$/D', $name) || preg_match('/^(?:mozzy|geckada)-[A-Za-z0-9._-]+\.(zip|mzb)$/D', $name));
}

function mozzy_assistance_set_name($id, $started, $component, $number = 1)
{
    $host = preg_replace('/^www\./', '', (string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $site = sanitize_key(explode('.', $host)[0]);
    return ($site ?: 'website').'-wp-'.$component.'-'.gmdate('d-M-Y-His', $started).'UTC-geckada-backup-'.$id.($number > 1 ? '-part-'.sprintf('%03d', $number) : '').'.zip';
}

function mozzy_assistance_set_group($name)
{
    if (preg_match('/-(?:mozzy|geckada)-backup-([A-Za-z0-9]{20})(?:-part-[0-9]+)?\.(zip|mzb)$/D', basename($name), $m)) { return $m[1]; }
    if (preg_match('/^(?:mozzy|geckada)-part-([A-Za-z0-9]{20})-/', basename($name), $m) || preg_match('/-([A-Za-z0-9]{20})\.(zip|mzb)$/D', basename($name), $m)) { return $m[1]; }
    return basename($name);
}

function mozzy_assistance_set_manifest($manifest)
{
    if (($manifest['format'] ?? '') !== 'mozzy-backup-set') { return null; }
    if (($manifest['format_version'] ?? 0) !== 2 || ! preg_match('/^[A-Za-z0-9]{20}$/D', $manifest['set_id'] ?? '') || ! is_array($manifest['parts'] ?? null) || count($manifest['parts']) > 10000 || ! $manifest['parts']) {
        throw new RuntimeException('The backup set manifest is incomplete or unsupported.');
    }
    $names = [];
    foreach ($manifest['parts'] as $part) {
        $name = $part['filename'] ?? '';
        if (! is_string($name) || basename($name) !== $name || ! mozzy_assistance_set_is_part($name) || mozzy_assistance_set_group($name) !== $manifest['set_id'] || isset($names[$name]) || ! preg_match('/^[a-f0-9]{64}$/D', $part['sha256'] ?? '') || ! is_int($part['bytes'] ?? null) || $part['bytes'] < 1 || $part['bytes'] > 128 * 1024 * 1024) {
            throw new RuntimeException('The backup set contains an invalid or duplicate part.');
        }
        $names[$name] = true;
    }
    return $manifest;
}

function mozzy_assistance_set_read_manifest($path)
{
    $zip = mozzy_assistance_zip_archive();
    if ($zip->open($path, MOZZY_ZIP_CHECKCONS) !== true) { throw new RuntimeException('The backup manifest ZIP is unreadable.'); }
    try {
        $stat = $zip->statName('mozzy-backup.json');
        if (! $stat || $stat['size'] > 16 * 1024 * 1024) { throw new RuntimeException('The backup manifest is missing or too large.'); }
        return json_decode($zip->getFromName('mozzy-backup.json'), true);
    } finally { $zip->close(); }
}

function mozzy_assistance_set_component($relative, $selection)
{
    foreach (['uploads', 'plugins', 'themes'] as $kind) {
        if (mozzy_assistance_backup_path_matches_root($relative, $selection[$kind.'_root'] ?? '')) { return $kind; }
    }
    return mozzy_assistance_backup_path_matches_root($relative, $selection['content_root'] ?? '') ? 'other' : 'core';
}

/** Group inventory on disk with resumable, bounded passes; never load the full list into memory. */
function mozzy_assistance_set_group_inventory(&$job)
{
    $groups = ['core', 'plugins', 'themes', 'uploads', 'other'];
    $index = (int) ($job['group_index'] ?? 0);
    $source = fopen($job['manifest_path'], 'rb');
    $target = fopen($job['manifest_path'].'.grouped', 'c+b');
    if (! $source || ! $target) { if ($source) fclose($source); if ($target) fclose($target); throw new RuntimeException('The grouped inventory could not be opened.'); }
    try {
        if (fseek($source, (int) ($job['group_offset'] ?? 0)) !== 0 || ! ftruncate($target, (int) ($job['group_bytes'] ?? 0)) || fseek($target, 0, SEEK_END) !== 0) { throw new RuntimeException('The grouped inventory checkpoint could not be resumed.'); }
        $deadline = microtime(true) + 2;
        for ($count = 0; $count < 10000 && microtime(true) < $deadline; $count++) {
            $line = fgets($source);
            if ($line === false) {
                if (! feof($source)) throw new RuntimeException('The inventory could not be read.');
                $job['group_index'] = ++$index; $job['group_offset'] = 0;
                if ($index === count($groups)) $job['group_ready'] = true;
                break;
            }
            $path = json_decode(trim($line), true);
            if (! is_string($path) || $path === '') throw new RuntimeException('The inventory contains an invalid path.');
            if (mozzy_assistance_set_component($path, $job['settings']['file_selection']) === $groups[$index]) {
                if (fwrite($target, $line) !== strlen($line)) throw new RuntimeException('The grouped inventory could not be written.');
            }
            $job['group_offset'] = ftell($source);
        }
        $job['group_bytes'] = ftell($target);
    } finally { fclose($source); fclose($target); }
}

function mozzy_assistance_set_build_step(&$job)
{
    if (! empty($job['group_inventory']) && empty($job['group_ready']) && $job['settings']['files'] === 'yes') { mozzy_assistance_set_group_inventory($job); return; }
    $inventory_path = $job['manifest_path'].(! empty($job['group_ready']) ? '.grouped' : '');
    if (isset($job['set_pending'])) {
        $pending = &$job['set_pending'];
        if ($pending['phase'] === 'encrypt') {
            mozzy_assistance_archive_encrypt_step($pending);
            return;
        }
        $path = $pending['encrypted_path'] ?: $pending['zip_path'];
        $transfer_started = microtime(true);
        $uploaded = mozzy_assistance_backup_upload_destinations($path, $job['context'] ?? []);
        $job['last_transfer_seconds'] = round(microtime(true) - $transfer_started, 3);
        $job['set_errors'] = array_merge($job['set_errors'] ?? [], $uploaded['errors']);
        $job['set_parts'][] = ['filename' => basename($path), 'bytes' => (int) filesize($path),
            'sha256' => hash_file('sha256', $path), 'component' => $pending['component'],
            'encrypted' => $job['encryption'] === 'yes', 'destinations' => $uploaded['results']];
        unset($job['set_pending']);
        return;
    }
    // Only remove plaintext from an already committed encrypted part.
    foreach ($job['set_parts'] as $part) {
        if (! empty($part['encrypted'])) {
            $plain = mozzy_assistance_backup_directory().'/.set-'.preg_replace('/\.mzb$/', '.zip', $part['filename']);
            if (is_file($plain)) { wp_delete_file($plain); }
        }
    }
    $database = $job['settings']['database'] === 'yes' && (int) ($job['set_db_offset'] ?? 0) < (int) filesize($job['database_path']);
    $inventory_size = is_file($inventory_path) ? filesize($inventory_path) : 0;
    if (! $database && ($job['settings']['files'] !== 'yes' || (int) $job['archive_offset'] >= $inventory_size)) {
        $manifest = ['format' => 'mozzy-backup-set', 'format_version' => 2, 'set_id' => $job['id'],
            'php_version'=>PHP_VERSION, 'wordpress_version'=>function_exists('get_bloginfo')?get_bloginfo('version'):'',
            'site_url' => home_url('/'), 'created_at' => gmdate('c', $job['started_at']), 'capture_finished_at' => gmdate('c'),
            'database' => $job['settings']['database'] === 'yes', 'files' => $job['settings']['files'] === 'yes',
            'table_prefix' => isset($GLOBALS['wpdb']) ? $GLOBALS['wpdb']->prefix : '', 'wordpress_url' => function_exists('site_url') ? site_url('/') : home_url('/'),
            'multisite' => function_exists('is_multisite') && is_multisite(), 'absolute_path'=>ABSPATH, 'roots'=>$job['settings']['file_selection'],
            'database_bytes' => is_file($job['database_path']) ? (int) filesize($job['database_path']) : 0, 'parts' => $job['set_parts']];
        mozzy_assistance_set_manifest($manifest);
        $zip = mozzy_assistance_zip_archive();
        if ($zip->open($job['zip_path'], MOZZY_ZIP_CREATE | MOZZY_ZIP_OVERWRITE) !== true || ! $zip->addFromString('mozzy-backup.json', wp_json_encode($manifest)) || ! $zip->close()) {
            throw new RuntimeException('The completed backup set manifest could not be written.');
        }
        @chmod($job['zip_path'], 0600);
        $job['phase'] = 'verify';
        return;
    }
    if (count($job['set_parts']) >= 10000) { throw new RuntimeException('The backup exceeded the supported number of parts.'); }
    $started = microtime(true);
    $fallback_zip = ! mozzy_assistance_zip_native();
    $limit = max(1024 * 1024, min(64 * 1024 * 1024, (int) apply_filters('mozzy_assistance_backup_part_bytes', 64 * 1024 * 1024)));
    if ($fallback_zip) { $limit = min($limit, 8 * 1024 * 1024); }
    $records = [];
    $bytes = 0;
    $component = $database ? 'database' : '';
    $inventory = $database ? null : fopen($inventory_path, 'rb');
    if (! $database && (! $inventory || fseek($inventory, $job['archive_offset']) !== 0)) { throw new RuntimeException('The backup inventory could not be resumed.'); }
    if ($database) { $limit = $job['component_part_bytes']['database'] ?? $limit; }
    if ($fallback_zip) { $limit = min($limit, 8 * 1024 * 1024); }
    $sources = [];
    try {
        while ($bytes < $limit && count($records) < 20000) {
            if ($database) {
                $path = $job['database_path']; $relative = 'database.sql'; $offset = (int) ($job['set_db_offset'] ?? 0);
            } else {
                $line_start = ftell($inventory);
                $line = fgets($inventory);
                if ($line === false) { break; }
                $relative = json_decode(trim($line), true);
                if (! is_string($relative) || $relative === '') { throw new RuntimeException('The backup inventory contains an invalid path.'); }
                $kind = mozzy_assistance_set_component($relative, $job['settings']['file_selection']);
                if ($component !== '' && $component !== $kind) { fseek($inventory, $line_start); break; }
                if ($component === '') { $limit = $job['component_part_bytes'][$kind] ?? $limit; if ($fallback_zip) { $limit = min($limit, 8 * 1024 * 1024); } }
                $component = $kind;
                $path = trailingslashit(ABSPATH).$relative;
                $offset = (int) ($job['set_file_offset'] ?? 0);
                $relative = 'site/'.$relative;
            }
            if (is_link($path) || ! is_file($path) || ! is_readable($path)) { throw new RuntimeException('A selected source file became unavailable: '.$relative); }
            if (! $database && strpos(wp_normalize_path((string) realpath($path)), trailingslashit(wp_normalize_path((string) realpath(ABSPATH)))) !== 0) { throw new RuntimeException('A source file moved outside the WordPress directory.'); }
            clearstatcache(true, $path);
            $total = (int) filesize($path);
            $signature = [$relative, $total, (int) filemtime($path)];
            if ($offset && ($job['set_source_signature'] ?? null) !== $signature) { throw new RuntimeException('A large source file changed while being backed up: '.$relative); }
            $length = min($total - $offset, $limit - $bytes);
            if ($length < 0) { throw new RuntimeException('A source file became smaller during backup.'); }
            $whole = $offset === 0 && $length === $total;
            $entry = $whole ? $relative : 'segments/'.count($records);
            $records[] = ['entry' => $entry, 'path' => $relative, 'offset' => $offset, 'length' => $length, 'total' => $total];
            $sources[] = $path;
            $bytes += $length;
            if ($database) { $job['set_db_offset'] = $offset + $length; }
            else {
                $job['set_file_offset'] = $offset + $length === $total ? 0 : $offset + $length;
                if ($job['set_file_offset']) { fseek($inventory, $line_start); }
                else { $job['files_archived']++; }
            }
            $job['set_source_signature'] = $signature;
            if ($database || (! $database && $job['set_file_offset'])) { break; }
        }
        if ($inventory) { $job['archive_offset'] = ftell($inventory); }
    } finally { if ($inventory) { fclose($inventory); } }
    if (! $records) { return; }
    $name = 'geckada-part-'.$job['id'].'-'.$component.'-'.sprintf('%05d', count($job['set_parts']) + 1).'.zip';
    if (! empty($job['readable_names'])) { $number = 1; foreach ($job['set_parts'] as $part) { if ($part['component'] === $component) $number++; } $name = mozzy_assistance_set_name($job['id'], $job['started_at'], $component, $number); }
    $path = mozzy_assistance_backup_directory().'/'.($job['encryption'] === 'yes' ? '.set-' : '').$name;
    $zip = mozzy_assistance_zip_archive();
    if ($zip->open($path, MOZZY_ZIP_CREATE | MOZZY_ZIP_OVERWRITE) !== true) { throw new RuntimeException('A new backup part could not be opened.'); }
    $opened = microtime(true);
    try {
        $meta = ['format' => 'mozzy-backup-part', 'site_url' => home_url('/'), 'set_id' => $job['id'], 'component' => $component, 'records' => $records];
        if (! $zip->addFromString('mozzy-backup.json', wp_json_encode($meta))) { throw new RuntimeException('The part metadata could not be written.'); }
        foreach ($records as $index => $record) {
            $ok = $record['length'] === 0 ? $zip->addFromString($record['entry'], '') : $zip->addFile($sources[$index], $record['entry'], $record['offset'], $record['length']);
            if (! $ok) { throw new RuntimeException('A source segment could not be added.'); }
            mozzy_assistance_backup_compress_entry($zip, $sources[$index], $record['entry']);
        }
        $queued = microtime(true);
        if (! $zip->close()) { throw new RuntimeException('The new backup part could not be finalized.'); }
    } catch (Throwable $error) { unset($zip); throw $error; }
    @chmod($path, 0600);
    $closed = microtime(true);
    // Adapt source bytes, without repeatedly rewriting any completed archive.
    // Only a full part provides useful sizing evidence. Do not let a small tail
    // shrink another component or let network speed change compression budgets.
    if ($bytes >= $limit * 0.9) {
        $execution = (int) ini_get('max_execution_time');
        $target_seconds = $execution > 0 ? max(2, min(8, $execution / 5)) : 8;
        $job['component_part_bytes'][$component] = max(8 * 1024 * 1024, min(64 * 1024 * 1024, (int) ($limit * max(0.5, min(1.5, $target_seconds / max(0.01, $closed - $queued))))));
    }
    $job['last_archive_metrics'] = ['open_ms' => (int) (($opened - $started) * 1000), 'queue_ms' => (int) (($queued - $opened) * 1000), 'close_ms' => (int) (($closed - $queued) * 1000), 'source_bytes' => $bytes, 'archive_bytes' => (int) filesize($path)];
    $check = mozzy_assistance_zip_archive();
    if ($check->open($path, MOZZY_ZIP_CHECKCONS) !== true || $check->numFiles !== count($records) + 1) { throw new RuntimeException('The new backup part failed verification.'); }
    $check->close();
    $encrypted_name = preg_replace('/\.zip$/', '.mzb', $name);
    $job['set_pending'] = ['id' => $job['id'], 'component' => $component, 'phase' => $job['encryption'] === 'yes' ? 'encrypt' : 'upload',
        'zip_path' => $path, 'encrypted_path' => $job['encryption'] === 'yes' ? mozzy_assistance_backup_directory().'/'.$encrypted_name : '',
        'filename' => $encrypted_name, 'started_at' => $job['started_at'], 'keep_plaintext' => true,
        'plaintext_sha256' => hash_file('sha256', $path), 'encryption_key_id' => $job['encryption_key_id'] ?? ''];
}

function mozzy_assistance_set_bootstrap_restore(&$job, $manifest)
{
    $manifest = mozzy_assistance_set_manifest($manifest);
    if (! $manifest) { return; }
    $job['set_manifest'] = $manifest;
    $job['set_index'] = 0;
    $job['set_record'] = 0;
    $job['set_inventory_bytes'] = 0;
    $job['set_inventory_offset'] = 0;
    $job['set_directory'] = mozzy_assistance_restore_directory().'/.restore-'.$job['id'].'-set';
    if (is_link($job['set_directory']) || ! wp_mkdir_p($job['set_directory'])) { throw new RuntimeException('The backup set staging directory is unavailable.'); }
    @chmod($job['set_directory'], 0700);
    $job['database_present'] = ! empty($manifest['database']);
    $job['phase'] = 'set_stage';
}

function mozzy_assistance_set_stage_step(&$job)
{
    $parts = $job['set_manifest']['parts'];
    if ($job['set_index'] >= count($parts)) {
        if (! empty($job['set_segment_path'])) { throw new RuntimeException('The backup set ends with an incomplete file.'); }
        if ($job['database_present'] && (! is_file($job['database_path']) || filesize($job['database_path']) !== ($job['set_manifest']['database_bytes'] ?? -1))) { throw new RuntimeException('The staged database size does not match the manifest.'); }
        $job['phase'] = 'set_files'; return;
    }
    $part = $parts[$job['set_index']];
    $path = ! empty($job['import_directory']) ? $job['import_directory'].'/'.$part['filename'] : mozzy_assistance_backup_existing_file($part['filename']);
    if ($path && (! is_file($path) || is_link($path))) $path = false;
    // Internal failure text is sanitized by the job handler and escaped by the UI renderer.
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
    if (! $path) { throw new RuntimeException('Missing backup part: '.$part['filename'].'. Download all parts before restoring.'); }
    if (empty($job['set_part_verified'])) {
    // Internal failure text is sanitized by the job handler and escaped by the UI renderer.
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        if ((int) filesize($path) !== $part['bytes'] || ! hash_equals($part['sha256'], hash_file('sha256', $path))) { throw new RuntimeException('A backup part failed its checksum: '.$part['filename']); }
        $job['set_part_verified'] = true;
    }
    if (! empty($part['encrypted'])) {
        if (! isset($job['set_decrypt'])) { $job['set_decrypt'] = ['phase' => 'decrypt', 'source_path' => $path, 'decrypted_path' => $job['set_directory'].'/part.zip', 'migration_source_host'=>$job['migration']['source_host'] ?? '']; }
        if ($job['set_decrypt']['phase'] === 'decrypt') { mozzy_assistance_archive_decrypt_step($job['set_decrypt']); return; }
        $path = $job['set_decrypt']['source_path'];
    }
    $meta = mozzy_assistance_set_read_manifest($path);
    if (($meta['format'] ?? '') !== 'mozzy-backup-part' || ($meta['set_id'] ?? '') !== $job['set_manifest']['set_id'] || ! is_array($meta['records'] ?? null) || count($meta['records']) > 20000) { throw new RuntimeException('A backup part has invalid identity or records.'); }
    if (array_sum(array_column($meta['records'], 'length')) > 64 * 1024 * 1024) { throw new RuntimeException('A backup part exceeds the staging size limit.'); }
    $zip = mozzy_assistance_zip_archive();
    if ($zip->open($path) !== true) { throw new RuntimeException('A verified backup part could not be reopened.'); }
    $deadline = microtime(true) + 4;
    try {
        while ($job['set_record'] < count($meta['records']) && microtime(true) < $deadline) {
            $record = $meta['records'][$job['set_record']];
            foreach (['offset', 'length', 'total'] as $key) { if (! is_int($record[$key] ?? null) || $record[$key] < 0) { throw new RuntimeException('Invalid part segment size.'); } }
            $relative = $record['path'] ?? '';
            if (! is_string($relative) || ! is_string($record['entry'] ?? null)) { throw new RuntimeException('Invalid backup entry path.'); }
            if ($relative !== 'database.sql' && mozzy_assistance_restore_safe_relative_path($relative) === false) { throw new RuntimeException('Unsafe path in a backup part.'); }
            if ((! empty($job['set_segment_path']) && ($job['set_segment_path'] !== $relative || $job['set_segment_offset'] !== $record['offset'])) || (empty($job['set_segment_path']) && $record['offset'] !== 0)) { throw new RuntimeException('A file segment is missing or out of order.'); }
            $stat = $zip->statName($record['entry'] ?? '');
            if (! $stat || $stat['size'] !== $record['length'] || $record['length'] > 64 * 1024 * 1024 || $record['offset'] + $record['length'] > $record['total']) { throw new RuntimeException('A backup segment has an invalid length.'); }
            $target = $relative === 'database.sql' ? $job['database_path'] : $job['set_directory'].'/'.hash('sha256', $relative);
            if (is_link($target)) { throw new RuntimeException('A staging path is a symbolic link.'); }
            clearstatcache(true, $target);
            if ($record['offset'] > (is_file($target) ? filesize($target) : 0)) { throw new RuntimeException('A backup file has a missing segment.'); }
            $source = $zip->getStream($record['entry']); $out = fopen($target, 'c+b');
            if (! $source || ! $out) { throw new RuntimeException('A segment could not be staged.'); }
            try {
                if (! ftruncate($out, $record['offset']) || fseek($out, $record['offset']) !== 0 || stream_copy_to_stream($source, $out, $record['length'] + 1) !== $record['length']) { throw new RuntimeException('A staged segment was incomplete.'); }
            } finally { fclose($source); fclose($out); }
            @chmod($target, 0600);
            if ($relative !== 'database.sql' && $record['offset'] + $record['length'] === $record['total']) {
                $inventory = fopen($job['set_directory'].'/inventory.jsonl', 'c+b');
                if (! $inventory) { throw new RuntimeException('The restore inventory is unavailable.'); }
                try {
                    $line = wp_json_encode([$relative, $record['total']])."\n";
                    if (! ftruncate($inventory, $job['set_inventory_bytes']) || fseek($inventory, 0, SEEK_END) !== 0 || fwrite($inventory, $line) !== strlen($line)) { throw new RuntimeException('The restore inventory could not be written.'); }
                    $job['set_inventory_bytes'] += strlen($line);
                } finally { fclose($inventory); }
            }
            $job['set_segment_path'] = $record['offset'] + $record['length'] < $record['total'] ? $relative : '';
            $job['set_segment_offset'] = $record['offset'] + $record['length'];
            $job['set_record']++;
        }
    } finally { $zip->close(); }
    if ($job['set_record'] >= count($meta['records'])) {
        $job['set_record'] = 0; $job['set_index']++; $job['set_part_verified'] = false;
        unset($job['set_decrypt']);
        // The next part may overwrite this bounded plaintext staging ZIP.
    }
}

function mozzy_assistance_set_restore_file_step(&$job)
{
    $inventory_path = $job['set_directory'].'/inventory.jsonl';
    if (! is_file($inventory_path) || $job['set_inventory_offset'] >= $job['set_inventory_bytes']) { $job['phase'] = $job['database_present'] ? 'database' : 'health'; return; }
    $inventory = fopen($inventory_path, 'rb');
    if (! $inventory || fseek($inventory, $job['set_inventory_offset']) !== 0) { throw new RuntimeException('The staged file inventory could not be resumed.'); }
    try { $record = json_decode(fgets($inventory), true); $next = ftell($inventory); } finally { fclose($inventory); }
    $relative = mozzy_assistance_restore_safe_relative_path($record[0] ?? '');
    if ($relative === false) { throw new RuntimeException('Unsafe staged restore path.'); }
    if (! empty($job['migration'])) $relative = mozzy_assistance_migration_map_path($relative, $job['migration']);
    $relative = mozzy_assistance_restore_safe_relative_path('site/'.$relative);
    if ($relative === false) throw new RuntimeException('The mapped restore path is unsafe.');
    if (mozzy_assistance_restore_file_is_protected($relative) || (! empty($job['migration']) && in_array($relative, ['.htaccess', '.user.ini', 'php.ini'], true)) || mozzy_assistance_restore_target_has_symlink($relative)) { $job['set_inventory_offset'] = $next; return; }
    $target = trailingslashit(ABSPATH).$relative;
    if (! wp_mkdir_p(dirname($target))) { throw new RuntimeException('A restore destination could not be created.'); }
    $temp = dirname($target).'/.mozzy-restore-'.$job['id'].'-'.sha1($relative).'.tmp';
    $offset = (int) ($job['set_copy_offset'] ?? 0);
    if (is_link($temp)) { throw new RuntimeException('A restore temporary path is a symbolic link.'); }
    $in = fopen($job['set_directory'].'/'.hash('sha256', $record[0]), 'rb'); $out = fopen($temp, 'c+b');
    if (! $in || ! $out) { throw new RuntimeException('A staged file could not be read or installed.'); }
    try {
        if (fseek($in, $offset) !== 0 || ! ftruncate($out, $offset) || fseek($out, $offset) !== 0) { throw new RuntimeException('A file restore checkpoint could not be resumed.'); }
        $copied = stream_copy_to_stream($in, $out, 16 * 1024 * 1024);
        if ($copied === false || ($copied === 0 && $offset < $record[1])) { throw new RuntimeException('A staged restore file is incomplete.'); }
        $job['set_copy_offset'] = $offset + $copied;
    } finally { fclose($in); fclose($out); }
    if ($job['set_copy_offset'] === $record[1]) {
    // A verified restore must atomically replace the local file; remote filesystem transports cannot guarantee this.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- Restores administrator-selected site files, not generated user uploads.
        if (! rename($temp, $target)) { throw new RuntimeException('A restored file could not be installed atomically.'); }
        @chmod($target, 0644);
        $job['set_copy_offset'] = 0; $job['set_inventory_offset'] = $next; $job['files_restored']++;
    }
}

function mozzy_assistance_set_cleanup_restore($job)
{
    $path = mozzy_assistance_restore_directory().'/.restore-'.$job['id'].'-set';
    if (! is_link($path) && is_dir($path)) {
        foreach (glob($path.'/*') ?: [] as $file) { if (is_file($file) || is_link($file)) { wp_delete_file($file); } }
        // Remove only this job's empty, private local staging directory after its contents are deleted.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        rmdir($path);
    }
}

function mozzy_assistance_set_restore_files_step(&$job)
{
    $deadline = microtime(true) + 4;
    for ($i = 0; $i < 1000 && $job['phase'] === 'set_files' && microtime(true) < $deadline; $i++) { mozzy_assistance_set_restore_file_step($job); }
}

/** Retention treats a manifest and its parts as one backup, including legacy ZIPs. */
function mozzy_assistance_set_expired_files($files, $retention, $pinned = '')
{
    $groups = [];
    foreach ($files as $file) {
        $group = mozzy_assistance_set_group($file['name']);
        if (! isset($groups[$group])) { $groups[$group] = ['files' => [], 'created' => 0, 'complete' => false]; }
        $groups[$group]['files'][] = $file;
        if (! mozzy_assistance_set_is_part($file['name'])) {
            $groups[$group]['complete'] = true;
            $groups[$group]['created'] = max($groups[$group]['created'], $file['created_at']);
        }
    }
    uasort($groups, function ($a, $b) { return $b['created'] <=> $a['created']; });
    $expired = []; $count = 0;
    foreach ($groups as $id => $group) {
        if (! $group['complete']) { continue; }
        $count++;
        if ($count > $retention && $id !== $pinned) { $expired = array_merge($expired, $group['files']); }
    }
    return $expired;
}

function mozzy_assistance_set_delete_files($filename)
{
    $id = mozzy_assistance_set_group($filename);
    foreach (mozzy_assistance_backup_storage_directories() as $directory) {
        foreach (glob($directory.'/*'.$id.'*') ?: [] as $path) {
            if (mozzy_assistance_set_is_part(basename($path)) && mozzy_assistance_set_group(basename($path)) === $id && ! is_link($path) && is_file($path) ) { wp_delete_file($path); if (is_file($path)) { return false; } }
        }
    }
    return true;
}

function mozzy_assistance_set_download_dialogs($history)
{
    foreach ($history as $item) {
        if (empty($item['parts'])) { continue; }
        $id = 'mozzy-set-download-'.substr(sha1($item['filename']), 0, 12);
        ?><dialog id="<?php echo esc_attr($id); ?>" class="mozzy-assistance-restore-dialog mozzy-backup-set-dialog" aria-label="Download backup set">
        <button type="button" class="mozzy-dialog-close" data-close-dialog aria-label="Close">×</button><h3>Download backup set</h3>
        <p>Keep the manifest and every part together. Restore uses the manifest to verify and assemble the complete backup.</p><ul>
        <?php foreach (array_merge([['filename' => $item['filename']]], $item['parts']) as $part) {
            $name = $part['filename'];
            $url = wp_nonce_url(admin_url('admin-post.php?action=mozzy_assistance_backup_download&file='.rawurlencode($name)), 'mozzy_assistance_backup_download_'.$name);
            ?><li><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($name === $item['filename'] ? 'Manifest' : $name); ?></a></li><?php
        } ?></ul></dialog><?php
    }
}

/** Read every page before making retention decisions; incomplete listings never delete data. */
function mozzy_assistance_set_google_files($token, $folder)
{
    $files = []; $page = '';
    for ($i = 0; $i < 50; $i++) {
        $args = ['q' => "'".str_replace("'", "\\'", $folder)."' in parents and trashed = false", 'spaces' => 'drive',
            'orderBy' => 'createdTime desc', 'fields' => 'nextPageToken,files(id,name,size,createdTime,md5Checksum,appProperties)', 'pageSize' => 1000];
        if ($page !== '') { $args['pageToken'] = $page; }
        $response = mozzy_assistance_backup_google_request('GET', add_query_arg($args, 'https://www.googleapis.com/drive/v3/files'), $token);
        $data = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
        if (! is_array($data) || wp_remote_retrieve_response_code($response) !== 200) { return new WP_Error('mozzy_set_list', 'Google Drive could not list all backup parts.'); }
        $files = array_merge($files, $data['files'] ?? []);
        $page = $data['nextPageToken'] ?? '';
        if ($page === '') { return $files; }
    }
    return new WP_Error('mozzy_set_list', 'The remote listing exceeded the supported number of pages. No retention cleanup was performed.');
}

function mozzy_assistance_set_recovery_step(&$job)
{
    if (! isset($job['set_manifest'])) {
        $path = $job['final_path'];
        if (! empty($job['set_validation']['encrypted'])) {
            if (! isset($job['set_decrypt'])) { $job['set_decrypt'] = ['phase' => 'decrypt', 'source_path' => $path, 'decrypted_path' => mozzy_assistance_backup_directory().'/.recovery-manifest-'.$job['id'].'.zip']; }
            if ($job['set_decrypt']['phase'] === 'decrypt') { mozzy_assistance_archive_decrypt_step($job['set_decrypt']); return; }
            $path = $job['set_decrypt']['source_path'];
        }
        $raw_manifest = mozzy_assistance_set_read_manifest($path);
        if (($raw_manifest['format'] ?? '') === 'mozzy-backup-part') { throw new RuntimeException('Select the backup set manifest, not an individual remote part.'); }
        $manifest = mozzy_assistance_set_manifest($raw_manifest);
        if (! $manifest) { mozzy_assistance_recovery_publish_verified($job, $job['set_validation'], $job['set_sha256']); return; }
        $job['set_manifest'] = $manifest; $job['set_index'] = 0;
    }
    if ($job['set_index'] >= count($job['set_manifest']['parts'])) {
        mozzy_assistance_recovery_publish_verified($job, $job['set_validation'], $job['set_sha256']); return;
    }
    $part = $job['set_manifest']['parts'][$job['set_index']];
    $target = mozzy_assistance_backup_directory().'/'.$part['filename'];
    if (is_link($target)) { throw new RuntimeException('A backup part destination is a symbolic link.'); }
    if (is_file($target)) {
        if (! hash_equals($part['sha256'], hash_file('sha256', $target))) { throw new RuntimeException('A different local file already uses a backup part name.'); }
        $job['set_index']++; $job['set_download_offset'] = 0; return;
    }
    $providers = mozzy_assistance_backup_providers(); $provider = $providers[$job['provider']] ?? [];
    $id = $part['destinations'][$job['provider']]['id'] ?? '';
    if (! $id || empty($provider['connected']) || ! is_callable($provider['download_callback'] ?? null)) { throw new RuntimeException('A required backup part is unavailable from this destination.'); }
    $temp = mozzy_assistance_backup_directory().'/.set-recovery-'.$job['id'].'-'.$job['set_index'].'.tmp';
    $result = call_user_func($provider['download_callback'], ['id' => $id, 'name' => $part['filename'], 'bytes' => $part['bytes']], $temp, (int) ($job['set_download_offset'] ?? 0));
    // Internal failure text is sanitized by the job handler and escaped by the UI renderer.
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
    if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
    $job['set_download_offset'] = (int) $result['offset'];
    if (! empty($result['complete'])) {
        clearstatcache(true, $temp);
        if (filesize($temp) !== $part['bytes'] || ! hash_equals($part['sha256'], hash_file('sha256', $temp))) { throw new RuntimeException('A downloaded backup part failed checksum verification.'); }
    // A verified restore must atomically replace the local file; remote filesystem transports cannot guarantee this.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- Restores administrator-selected site files, not generated user uploads.
        if (! rename($temp, $target)) { throw new RuntimeException('A verified backup part could not be saved.'); }
        @chmod($target, 0600); $job['set_index']++; $job['set_download_offset'] = 0;
    }
}
