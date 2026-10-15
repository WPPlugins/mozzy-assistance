<?php
/** Chunked backup-set import and explicit restore/migration preparation. */
defined('ABSPATH') || exit;
require_once __DIR__.'/migration.php';
require_once __DIR__.'/restore-preflight.php';

function mozzy_assistance_import_directory($id)
{
    if (! preg_match('/^[A-Za-z0-9]{20}$/D', $id)) throw new RuntimeException('Invalid import session.');
    return mozzy_assistance_backup_directory().'/.import-'.$id;
}

function mozzy_assistance_import_save($state)
{
    $directory = mozzy_assistance_import_directory($state['id']);
    $state['updated_at'] = time();
    $path = $directory.'/state.json';
    if (file_put_contents($path.'.tmp', wp_json_encode($state), LOCK_EX) === false || ! rename($path.'.tmp', $path)) throw new RuntimeException('The import checkpoint could not be saved.');
    @chmod($path, 0600);
}

function mozzy_assistance_import_load($id, $background = false)
{
    $path = mozzy_assistance_import_directory($id).'/state.json';
    if (is_link($path) || ! is_file($path)) throw new RuntimeException('The import session is unavailable.');
    $state = json_decode(file_get_contents($path), true);
    if (! is_array($state) || (!$background && ($state['owner'] ?? 0) !== get_current_user_id()) || time() - ($state['updated_at'] ?? 0) > DAY_IN_SECONDS) throw new RuntimeException('This import session expired or belongs to another administrator.');
    return $state;
}

function mozzy_assistance_import_create($mode, $recovery_key = '')
{
    if (! in_array($mode, ['restore', 'migrate'], true)) throw new RuntimeException('Select Restore or Migrate.');
    if (is_multisite()) throw new RuntimeException('This wizard currently supports single-site WordPress installations.');
    $prepared = mozzy_assistance_backup_prepare_directory();
    if (is_wp_error($prepared)) throw new RuntimeException($prepared->get_error_message());
    $id = wp_generate_password(20, false, false); $directory = mozzy_assistance_import_directory($id);
    if (! wp_mkdir_p($directory) || is_link($directory)) throw new RuntimeException('Private import storage could not be created.');
    @chmod($directory, 0700);
    $state = ['id'=>$id, 'owner'=>get_current_user_id(), 'mode'=>$mode, 'phase'=>'upload', 'files'=>[], 'archives'=>[], 'created_at'=>time(), 'target_url'=>rtrim(home_url('/'), '/')];
    if ($recovery_key !== '') {
        if (strlen($recovery_key) > 16384) throw new RuntimeException('The recovery key is too large.');
        $payload = json_decode($recovery_key, true);
        $key = is_array($payload) ? base64_decode($payload['key'] ?? '', true) : false;
        $host = strtolower((string) ($payload['site_host'] ?? ''));
        if (($payload['format'] ?? '') !== 'mozzy-assistance-recovery-key' || ($payload['version'] ?? 0) !== 1 || ! preg_match('/^[a-z0-9.-]+$/D', $host) || ! is_string($key) || strlen($key) !== 32 || ! hash_equals($payload['key_id'] ?? '', mozzy_assistance_encryption_key_id($key))) throw new RuntimeException('Select a valid Geckada recovery-key JSON file.');
        if ($mode === 'restore' && $host !== strtolower(wp_parse_url(home_url('/'), PHP_URL_HOST))) throw new RuntimeException('Choose Migrate to import a key belonging to another domain.');
        $stored = mozzy_assistance_encryption_store_key($key, false);
        if (function_exists('sodium_memzero')) sodium_memzero($key);
        if (is_wp_error($stored)) throw new RuntimeException($stored->get_error_message());
        $state['key_host'] = $host;
    }
    mozzy_assistance_import_save($state);
    if (function_exists('wp_next_scheduled') && ! wp_next_scheduled('mozzy_assistance_import_cleanup')) wp_schedule_single_event(time() + DAY_IN_SECONDS, 'mozzy_assistance_import_cleanup');
    return $state;
}

function mozzy_assistance_import_chunk(&$state, $filename, $total, $offset, $temporary)
{
    if (! in_array($state['phase'], ['upload', 'cloud'], true)) throw new RuntimeException('This import is already being verified.');
    if (! is_string($filename) || basename($filename) !== $filename || strlen($filename) > 240 || ! preg_match('/\.(zip|mzb)$/iD', $filename) || $total < 1 || $offset < 0 || $offset >= $total) throw new RuntimeException('Select ZIP or encrypted MZB backup files with valid names.');
    $bytes = filesize($temporary);
    $limit = $state['phase'] === 'cloud' ? 32 * 1024 * 1024 : 2 * 1024 * 1024;
    if ($bytes < 1 || $bytes > $limit || $offset + $bytes > $total) throw new RuntimeException('The upload chunk has an invalid size.');
    $key = hash('sha256', $filename); $path = mozzy_assistance_import_directory($state['id']).'/upload-'.$key;
    if (! isset($state['files'][$key])) {
        if ($offset !== 0 || count($state['files']) >= 10001) throw new RuntimeException('Start the file from its first chunk.');
        $free = disk_free_space(dirname($path));
        if ($free !== false && $free < $total + 20 * 1024 * 1024) throw new RuntimeException('The host does not have enough free space to receive this file.');
        $state['files'][$key] = ['name'=>$filename, 'total'=>$total, 'offset'=>0, 'path'=>$path];
    }
    $file = &$state['files'][$key];
    if ($file['total'] !== $total || is_link($path)) throw new RuntimeException('The uploaded file changed during transfer.');
    // Replayed chunks are acknowledged; an uncommitted tail is truncated on retry.
    if ($offset < $file['offset']) return $file['offset'];
    if ($offset !== $file['offset']) throw new RuntimeException('Upload checkpoint mismatch. Retry from the confirmed offset.');
    $in = fopen($temporary, 'rb'); $out = fopen($path, 'c+b');
    if (! $in || ! $out) throw new RuntimeException('The upload could not be saved.');
    try {
        if (! ftruncate($out, $offset) || fseek($out, $offset) !== 0 || stream_copy_to_stream($in, $out) !== $bytes) throw new RuntimeException('The upload chunk was incomplete.');
    } finally { fclose($in); fclose($out); }
    @chmod($path, 0600); $file['offset'] = $offset + $bytes;
    mozzy_assistance_import_save($state);
    return $file['offset'];
}

function mozzy_assistance_import_entry_name($name)
{
    if (! is_string($name) || strlen($name) > 1000 || strpos($name, '\\') !== false || substr($name, 0, 1) === '/') throw new RuntimeException('The bundle contains an unsafe entry path.');
    foreach (explode('/', rtrim($name, '/')) as $segment) if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/[\x00-\x1f]/', $segment)) throw new RuntimeException('The bundle contains an unsafe entry path.');
    $basename = basename($name);
    if (! mozzy_assistance_set_safe_name($basename)) throw new RuntimeException('The bundle contains a file that is not a Geckada backup part or manifest.');
    return $basename;
}

/** Read Geckada's stored ZIP64 download wrapper without requiring native ZIP. */
function mozzy_assistance_import_stored_bundle_step(&$state, $file)
{
    $in = fopen($file['path'], 'rb');
    if (! $in) throw new RuntimeException('The uploaded bundle is unavailable.');
    try {
        fseek($in, (int) ($state['bundle_offset'] ?? 0));
        $header = fread($in, 30);
        if (substr($header, 0, 4) === "PK\x01\x02") {
            fseek($in, -22, SEEK_END);
            if (substr(fread($in, 22), 0, 4) !== "PK\x05\x06") throw new RuntimeException('The backup bundle was truncated.');
            $state['file_index'] = (int) ($state['file_index'] ?? 0) + 1; $state['bundle_offset'] = 0; return;
        }
        if (strlen($header) !== 30) throw new RuntimeException('The backup bundle header is incomplete.');
        $meta = unpack('Vsignature/vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname_length/vextra_length', $header);
        if ($meta['signature'] !== 0x04034b50 || $meta['method'] !== 0 || $meta['flags'] !== 8 || $meta['size'] !== 0xffffffff || $meta['compressed'] !== 0xffffffff) throw new RuntimeException('The stored ZIP64 backup bundle has an unsupported entry.');
        $raw_name = mozzy_assistance_encryption_read_exact($in, $meta['name_length']);
        $extra = mozzy_assistance_encryption_read_exact($in, $meta['extra_length']);
        $name = mozzy_assistance_import_entry_name($raw_name);
        if (! is_string($extra) || strlen($extra) < 20 || unpack('vid/vlength', substr($extra, 0, 4)) !== ['id'=>1, 'length'=>16]) throw new RuntimeException('The ZIP64 size metadata is invalid.');
        $sizes = unpack('Vsize/Vhigh/Vcompressed/Vcompressed_high', substr($extra, 4, 16));
        if ($sizes['high'] !== 0 || $sizes['compressed_high'] !== 0 || $sizes['size'] !== $sizes['compressed'] || $sizes['size'] < 1 || $sizes['size'] > 128 * 1024 * 1024) throw new RuntimeException('The ZIP64 entry exceeds the backup-part size limit.');
        $directory = mozzy_assistance_import_directory($state['id']);
        $free = disk_free_space($directory);
        if ($free !== false && $free < $sizes['size'] + 20 * 1024 * 1024) throw new RuntimeException('There is not enough space to unpack this backup part.');
        $path = $directory.'/unpack-'.hash('sha256', $name); $out = fopen($path, 'wb');
        if (! $out) throw new RuntimeException('A ZIP64 bundle entry could not be saved.');
        try { if (stream_copy_to_stream($in, $out, $sizes['size']) !== $sizes['size']) throw new RuntimeException('A ZIP64 bundle entry is incomplete.'); } finally { fclose($out); }
        @chmod($path, 0600);
        $descriptor = mozzy_assistance_encryption_read_exact($in, 24);
        if (! is_string($descriptor) || strlen($descriptor) !== 24) throw new RuntimeException('A ZIP64 entry checksum is incomplete.');
        $check = unpack('Vsignature/Vcrc/Vsize/Vhigh/Vcompressed/Vcompressed_high', $descriptor);
        if ($check['signature'] !== 0x08074b50 || $check['size'] !== $sizes['size'] || $check['compressed'] !== $sizes['size'] || $check['high'] !== 0 || $check['compressed_high'] !== 0 || sprintf('%08x', $check['crc']) !== hash_file('crc32b', $path)) throw new RuntimeException('A ZIP64 bundle entry failed its checksum.');
        mozzy_assistance_import_register_archive($state, $name, $path);
        $state['bundle_offset'] = ftell($in);
    } finally { fclose($in); }
}

function mozzy_assistance_import_extract_step(&$state)
{
    $keys = array_keys($state['files']); $index = (int) ($state['file_index'] ?? 0);
    if ($index >= count($keys)) { $state['phase'] = 'manifest'; return; }
    $file = $state['files'][$keys[$index]];
    // Recover an atomic archive promotion if PHP stopped before its checkpoint.
    if (!is_file($file['path']) && is_file(mozzy_assistance_import_directory($state['id']).'/'.$file['name'])) $file['path']=mozzy_assistance_import_directory($state['id']).'/'.$file['name'];
    if ($file['offset'] !== $file['total']) throw new RuntimeException('Finish uploading every selected file before verification.');
    if (preg_match('/\.mzb$/iD', $file['name'])) {
        mozzy_assistance_import_register_archive($state, $file['name'], $file['path']);
        $state['file_index'] = $index + 1; return;
    }
    $first_header = file_get_contents($file['path'], false, null, 0, 30);
    if (strlen($first_header) === 30 && substr($first_header, 6, 4) === "\x08\x00\x00\x00" && substr($first_header, 18, 8) === str_repeat("\xff", 8)) {
        mozzy_assistance_import_stored_bundle_step($state, $file); return;
    }
    $zip = mozzy_assistance_zip_archive();
    if ($zip->open($file['path'], MOZZY_ZIP_CHECKCONS) !== true) throw new RuntimeException('An uploaded ZIP is damaged.');
    try {
        if ($zip->locateName('mozzy-backup.json') !== false) {
            mozzy_assistance_import_register_archive($state, $file['name'], $file['path']);
            $state['file_index'] = $index + 1; return;
        }
        if ($zip->numFiles > 20002) throw new RuntimeException('The bundle contains too many entries.');
        $entry = (int) ($state['entry_index'] ?? 0);
        if ($entry >= $zip->numFiles) { $state['file_index'] = $index + 1; $state['entry_index'] = 0; return; }
        $stat = $zip->statIndex($entry);
        if (! $stat) throw new RuntimeException('A bundle entry is unreadable.');
        $state['entry_index'] = $entry + 1;
        if (substr($stat['name'], -1) === '/') {
            // Only directory placeholders are ignored; traversal is never extracted.
            mozzy_assistance_import_entry_name($stat['name'].'geckada-directory-placeholder.zip');
            return;
        }
        $name = mozzy_assistance_import_entry_name($stat['name']);
        if ($stat['size'] < 1 || $stat['size'] > 128 * 1024 * 1024) throw new RuntimeException('A bundle entry exceeds the 128 MiB backup-part limit.');
        $free = disk_free_space(mozzy_assistance_import_directory($state['id']));
        if ($free !== false && $free < $stat['size'] + 20 * 1024 * 1024) throw new RuntimeException('There is not enough space to unpack this backup part.');
        if (method_exists($zip, 'getExternalAttributesIndex')) {
            $opsys = 0; $attributes = 0; $zip->getExternalAttributesIndex($entry, $opsys, $attributes);
            if ($opsys === 3 && (($attributes >> 16) & 0170000) === 0120000) throw new RuntimeException('Symbolic links are not accepted in backup bundles.');
        }
        $path = mozzy_assistance_import_directory($state['id']).'/unpack-'.hash('sha256', $name);
        $in = $zip->getStream($stat['name']); $out = fopen($path, 'wb');
        if (! $in || ! $out) throw new RuntimeException('A bundle entry could not be opened.');
        try { if (stream_copy_to_stream($in, $out, $stat['size'] + 1) !== $stat['size']) throw new RuntimeException('A bundle entry is incomplete.'); }
        finally { fclose($in); fclose($out); }
        if (isset($stat['crc']) && sprintf('%08x', $stat['crc'] & 0xffffffff) !== hash_file('crc32b', $path)) throw new RuntimeException('A bundle entry failed its ZIP integrity check.');
        @chmod($path, 0600);
        mozzy_assistance_import_register_archive($state, $name, $path);
    } finally { $zip->close(); }
}

function mozzy_assistance_import_register_archive(&$state, $name, $path)
{
    mozzy_assistance_import_entry_name($name);
    if (filesize($path) > 128 * 1024 * 1024) throw new RuntimeException('A backup part exceeds the supported size.');
    $target = mozzy_assistance_import_directory($state['id']).'/'.$name;
    if (isset($state['archives'][$name])) throw new RuntimeException('The upload contains duplicate backup filenames. Select each part once.');
    if (is_link($target)) throw new RuntimeException('A backup part destination is a symbolic link.');
    // A completed private download can become its archive without another full copy.
    $received = array_column($state['files'], 'path');
    $move = in_array($path, $received, true) || strpos(basename($path), 'unpack-') === 0;
    if ($path !== $target && ! ($move ? rename($path, $target) : copy($path, $target))) throw new RuntimeException('The uploaded part could not be saved.');
    $state['archives'][$name] = filesize($target);
}

function mozzy_assistance_import_manifest_step(&$state)
{
    $candidates = array_values(array_filter(array_keys($state['archives']), function ($name) { return ! mozzy_assistance_set_is_part($name); }));
    if (count($candidates) !== 1) throw new RuntimeException('Upload exactly one master manifest and all of its parts from the same backup set.');
    $state['filename'] = $candidates[0];
    $path = mozzy_assistance_import_directory($state['id']).'/'.$state['filename'];
    if (substr($path, -4) === '.mzb') {
        if (empty($state['decrypt'])) $state['decrypt'] = ['phase'=>'decrypt', 'source_path'=>$path, 'decrypted_path'=>mozzy_assistance_import_directory($state['id']).'/manifest.zip', 'migration_source_host'=>$state['key_host'] ?? ''];
        if ($state['decrypt']['phase'] === 'decrypt') { mozzy_assistance_archive_decrypt_step($state['decrypt']); return; }
        $path = $state['decrypt']['source_path'];
    }
    $manifest = mozzy_assistance_set_manifest(mozzy_assistance_set_read_manifest($path));
    if (! $manifest) throw new RuntimeException('This wizard requires a Geckada multipart backup-set manifest.');
    if (! empty($manifest['multisite'])) throw new RuntimeException('Multisite migration is not supported by this wizard.');
    $context = mozzy_assistance_migration_context($manifest);
    if ($state['mode'] === 'restore' && $context['source_url'] !== $context['target_url']) throw new RuntimeException('This backup is from another URL. Start a new import and choose Migrate to this website.');
    if (! empty($state['key_host']) && $state['key_host'] !== $context['source_host']) throw new RuntimeException('The recovery key belongs to a different source domain.');
    $missing = [];
    foreach ($manifest['parts'] as $part) if (! isset($state['archives'][$part['filename']])) $missing[] = $part['filename'];
    if ($missing) throw new RuntimeException('Missing '.count($missing).' backup part(s): '.implode(', ', array_slice($missing, 0, 3)).'. Upload the complete set again.');
    if (count($state['archives']) !== count($manifest['parts']) + 1) throw new RuntimeException('The upload contains extra files from another backup set.');
    $state['manifest'] = $manifest; $state['context'] = $context;
    $state['verify_index'] = 0; $state['uncompressed_bytes'] = 0; $state['components'] = []; $state['phase'] = 'verify';
}

function mozzy_assistance_import_verify_step(&$state)
{
    $index = $state['verify_index']; $manifest = $state['manifest'];
    if ($index >= count($manifest['parts'])) {
        $free = disk_free_space(mozzy_assistance_import_directory($state['id']));
        $state['required_bytes'] = $state['uncompressed_bytes'] * 2 + 128 * 1024 * 1024;
        if ($free !== false && $free < $state['required_bytes']) throw new RuntimeException('Not enough disk space to stage this backup safely. At least '.size_format($state['required_bytes']).' free is required.');
        $preview = ['id'=>$state['id'], 'database_path'=>mozzy_assistance_backup_directory().'/.restore-'.$state['id'].'.sql', 'import_directory'=>mozzy_assistance_import_directory($state['id']), 'migration'=>$state['context']];
        mozzy_assistance_set_bootstrap_restore($preview, $manifest);
        $state['preview'] = $preview; $state['phase'] = 'stage'; return;
    }
    $part = $manifest['parts'][$index]; $path = mozzy_assistance_import_directory($state['id']).'/'.$part['filename'];
    if (filesize($path) !== $part['bytes'] || ! hash_equals($part['sha256'], hash_file('sha256', $path))) throw new RuntimeException('A backup part failed its checksum: '.$part['filename']);
    if (! empty($part['encrypted'])) {
        if (empty($state['part_decrypt'])) $state['part_decrypt'] = ['phase'=>'decrypt','source_path'=>$path,'decrypted_path'=>mozzy_assistance_import_directory($state['id']).'/verify-part.zip','migration_source_host'=>$state['context']['source_host']];
        if ($state['part_decrypt']['phase'] === 'decrypt') { mozzy_assistance_archive_decrypt_step($state['part_decrypt']); return; }
        $path = $state['part_decrypt']['source_path'];
    }
    $meta = mozzy_assistance_set_read_manifest($path);
    if (($meta['format'] ?? '') !== 'mozzy-backup-part' || ($meta['set_id'] ?? '') !== $manifest['set_id'] || ($meta['component'] ?? '') !== ($part['component'] ?? '') || ! is_array($meta['records'] ?? null)) throw new RuntimeException('A part has the wrong backup-set identity.');
    $state['uncompressed_bytes'] += array_sum(array_column($meta['records'], 'length'));
    $component = $part['component'];
    $state['components'][$component] = ($state['components'][$component] ?? 0) + $part['bytes'];
    $state['verify_index']++; unset($state['part_decrypt']);
}

function mozzy_assistance_import_paths_step(&$state)
{
    $path = $state['preview']['set_directory'].'/inventory.jsonl';
    if (! is_file($path)) { $state['phase'] = 'database'; return; }
    if(empty($state['preflight_wordpress']))$state['preflight_wordpress']=mozzy_assistance_restore_preflight_wordpress($state);
    $handle = fopen($path, 'rb');
    if (! $handle) throw new RuntimeException('The staged file inventory is unavailable.');
    fseek($handle, (int) ($state['path_offset'] ?? 0)); $deadline = microtime(true) + 3;
    try {
        for ($i = 0; $i < 500 && microtime(true) < $deadline; $i++) {
            $line = fgets($handle);
            if ($line === false) { $state['phase'] = 'database'; return; }
            $record = json_decode($line, true);
            $relative = mozzy_assistance_restore_safe_relative_path($record[0] ?? '');
            if ($relative === false) throw new RuntimeException('An imported file has an unsafe path.');
            $mapped = mozzy_assistance_migration_map_path($relative, $state['context']);
            if (mozzy_assistance_restore_safe_relative_path('site/'.$mapped) === false) throw new RuntimeException('An imported file maps to an unsafe destination.');
            if (mozzy_assistance_restore_file_is_protected($mapped) || in_array($mapped, ['.htaccess','.user.ini','php.ini'], true) || mozzy_assistance_restore_target_has_symlink($mapped)) {
                $state['protected_files'] = (int) ($state['protected_files'] ?? 0) + 1;
            } else {
                // Staging keys include the original site/ prefix, before destination mapping.
                mozzy_assistance_restore_preflight_file($state['preview']['set_directory'].'/'.hash('sha256',$record[0]),$mapped,$state['preflight_wordpress']);
                $parent = dirname(ABSPATH.$mapped);
                while (! is_dir($parent) && $parent !== dirname($parent)) $parent = dirname($parent);
                if (! is_writable($parent) || (is_file(ABSPATH.$mapped) && ! is_writable(ABSPATH.$mapped))) throw new RuntimeException('The destination cannot write '.$mapped.'. Fix its permissions before restoring.');
            }
            $state['path_offset'] = ftell($handle);
        }
    } finally { fclose($handle); }
}

function mozzy_assistance_import_database_step(&$state)
{
    $preview = &$state['preview'];
    if (empty($preview['database_present'])) { $state['phase'] = 'ready'; return; }
    $handle = fopen($preview['database_path'], 'rb');
    if (! $handle) throw new RuntimeException('The staged database is missing.');
    $offset = (int) ($state['sql_offset'] ?? 0); fseek($handle, $offset);
    $deadline = microtime(true) + 3;
    try {
        if (empty($state['sql_pass'])) $state['sql_pass'] = 'scan';
        $output = $preview['database_path'].'.prepared';
        $out = $state['sql_pass'] === 'transform' ? fopen($output, 'c+b') : null;
        if ($out && (! ftruncate($out, (int) ($state['sql_bytes'] ?? 0)) || fseek($out, 0, SEEK_END) !== 0)) throw new RuntimeException('The prepared database checkpoint is unavailable.');
        try {
            for ($i = 0; $i < 100 && microtime(true) < $deadline; $i++) {
                $statement = mozzy_assistance_migration_read_statement($handle);
                if ($statement === null) {
                    if ($state['sql_pass'] === 'scan') {
                        if (count($state['prefix_candidates'] ?? []) !== 1) throw new RuntimeException('The backup must contain exactly one WordPress options table to migrate its database.');
                        $prefix = array_keys($state['prefix_candidates'])[0];
                        if ($state['context']['source_prefix'] !== '' && $state['context']['source_prefix'] !== $prefix) throw new RuntimeException('The database table prefix does not match the manifest.');
                        foreach(['options','users','usermeta','posts','postmeta','terms','term_taxonomy','term_relationships','termmeta','comments','commentmeta']as$table)if(empty($state['database_tables'][$prefix.$table]))throw new RuntimeException('The backup database is missing its '.$table.' table.');
                        $state['context']['source_prefix'] = $prefix; $preview['migration'] = $state['context'];
                        $state['sql_pass'] = 'transform'; $state['sql_offset'] = 0; return;
                    }
                    if (! rename($output, $preview['database_path'])) throw new RuntimeException('The prepared database could not be saved.');
                    @chmod($preview['database_path'], 0600); $state['phase'] = 'ready'; return;
                }
                if ($state['sql_pass'] === 'scan') {
                    if (preg_match('/^CREATE TABLE `([A-Za-z0-9_]+)`/', $statement, $created)) $state['database_tables'][$created[1]]=true;
                    if (preg_match('/^CREATE TABLE `([A-Za-z0-9_]+)options`/', $statement, $match)) $state['prefix_candidates'][$match[1]] = true;
                } else {
                    $prepared = mozzy_assistance_migration_sql($statement, $state['context']);
                    if (fwrite($out, $prepared) !== strlen($prepared)) throw new RuntimeException('The prepared database could not be written.');
                    $state['sql_bytes'] = ftell($out);
                }
                $state['sql_offset'] = ftell($handle);
            }
        } finally { if ($out) fclose($out); }
    } finally { fclose($handle); }
}

function mozzy_assistance_import_summary($state)
{
    $summary = ['session'=>$state['id'], 'phase'=>$state['phase'], 'message'=>'Preparing your backup…'];
    $messages = ['extract'=>'Unpacking backup files…', 'manifest'=>'Reading the master manifest…','verify'=>'Checking every backup part…','stage'=>'Reconstructing files in private staging…','paths'=>'Checking destination file paths and permissions…','database'=>'Preparing database URLs and table prefixes…','ready'=>'Backup verified. Review the destination before continuing.'];
    $summary['message'] = $messages[$state['phase']] ?? $summary['message'];
    if ($state['phase'] === 'cloud') {
        $downloaded = array_sum(array_column($state['files'], 'offset'));
        $summary['bytes_per_second']=(int)($state['cloud_bytes_per_second'] ?? 0);
        $summary['remaining_seconds']=$summary['bytes_per_second']>0?(int)ceil(($state['cloud_total']-$downloaded)/$summary['bytes_per_second']):null;
        $summary['message'] = 'Fetching backup… '.size_format($downloaded, 1).' of '.size_format($state['cloud_total'], 1);
        if($summary['bytes_per_second']>0)$summary['message'].=' · '.size_format($summary['bytes_per_second'],1).'/s';
        $summary['progress'] = (int) (100 * $downloaded / max(1, $state['cloud_total']));
        return $summary;
    }
    $summary['progress'] = $state['phase'] === 'ready' ? 100 : ($state['phase'] === 'stage' ? 50 + (int) (25 * $state['preview']['set_index'] / max(1, count($state['manifest']['parts']))) : ($state['phase'] === 'verify' ? 20 + (int) (30 * $state['verify_index'] / max(1, count($state['manifest']['parts']))) : ($state['phase'] === 'database' ? 85 : 5)));
    if ($state['phase'] === 'ready') {
        $summary['automatic_restore']=!empty($state['automatic_restore']);
        $summary += ['source_url'=>$state['context']['source_url'], 'target_url'=>$state['context']['target_url'], 'source_prefix'=>$state['context']['source_prefix'], 'target_prefix'=>$state['context']['target_prefix'], 'mode'=>$state['mode'], 'parts'=>count($state['manifest']['parts']), 'components'=>array_map(function ($bytes) { return size_format($bytes, 1); }, $state['components']), 'size'=>size_format(array_sum($state['archives']), 1), 'expanded_size'=>size_format($state['uncompressed_bytes'], 1), 'protected_files'=>(int)($state['protected_files'] ?? 0), 'database'=>! empty($state['manifest']['database'])];
    }
    return $summary;
}

function mozzy_assistance_import_start_restore(&$state, $confirmation)
{
    if ($state['phase'] !== 'ready' || ! hash_equals($state['mode'] === 'migrate' ? 'MIGRATE' : 'RESTORE', $confirmation)) throw new RuntimeException('Type the confirmation word exactly after reviewing the backup.');
    if ($state['target_url'] !== rtrim(home_url('/'), '/')) throw new RuntimeException('The destination URL changed. Start a fresh import.');
    if (mozzy_assistance_restore_job() || mozzy_assistance_backup_job() || mozzy_assistance_recovery_job() || (function_exists('mozzy_assistance_protected_update_job') && mozzy_assistance_protected_update_job())) throw new RuntimeException('Wait for the active backup, restore or update to finish.');
    $token=bin2hex(random_bytes(32));
    update_option('mozzy_assistance_restore_poll', ['hash'=>hash('sha256',$token),'expires'=>time()+8*HOUR_IN_SECONDS,'source_filename'=>$state['filename']], false);
    // The private prepared files become the resumable restore source after confirmation.
    $filename = $state['filename']; $path = mozzy_assistance_import_directory($state['id']).'/'.$filename;
    $request = ['state'=>'awaiting_prebackup', 'source_filename'=>$filename, 'source_sha256'=>hash_file('sha256', $path), 'requested_at'=>time(), 'requested_by'=>get_current_user_id(), 'import_session'=>$state['id'], 'migration'=>$state['context']];
    mozzy_assistance_restore_install_guard();
    mozzy_assistance_restore_pause_connection($request);
    update_option('mozzy_assistance_restore_request', $request, false);
    $backup = mozzy_assistance_backup_run(['purpose'=>'pre_restore', 'restore_source'=>$filename, 'recovery_local_safety'=>'yes']);
    if (is_wp_error($backup)) { if(!is_file(mozzy_assistance_restore_directory().'/.restore-site.lock'))mozzy_assistance_restore_remove_guard(); delete_option('mozzy_assistance_restore_request'); throw new RuntimeException($backup->get_error_message()); }
    $request['backup_job_id'] = $backup['job_id']; update_option('mozzy_assistance_restore_request', $request, false);
    $state['phase'] = 'started'; mozzy_assistance_import_save($state);
    mozzy_assistance_restore_status('preparing', 'Creating the destination safety backup before restoring the imported set…', ['progress'=>1, 'source_filename'=>$filename]);
    return $token;
}

function mozzy_assistance_import_cleanup($state)
{
    if(function_exists('wp_clear_scheduled_hook'))wp_clear_scheduled_hook('mozzy_assistance_import_process',[$state['id']]);
    if (! empty($state['preview'])) mozzy_assistance_set_cleanup_restore($state['preview']);
    if (! empty($state['preview']['database_path'])) wp_delete_file($state['preview']['database_path']);
    $directory = mozzy_assistance_import_directory($state['id']);
    if (! is_link($directory) && is_dir($directory)) {
        foreach (glob($directory.'/*') ?: [] as $file) if (is_file($file) && ! is_link($file)) wp_delete_file($file);
        @rmdir($directory);
    }
}

/** Run several resumable steps per PHP bootstrap, with a cooperative host-safe budget. */
function mozzy_assistance_import_prepare_batch(&$state)
{
    $budget=min(8,max(1,(int)ini_get('max_execution_time')-5));
    if ((int)ini_get('max_execution_time')===0) $budget=8;
    $deadline=microtime(true)+$budget;
    $import_directory=mozzy_assistance_import_directory($state['id']);
    for ($i=0;$i<64 && !in_array($state['phase'],['ready','started','error'],true);$i++) {
        $started=microtime(true); $phase=$state['phase'];
        if ($state['phase'] === 'upload') { if (! $state['files']) throw new RuntimeException('Select the complete backup set first.'); $state['phase'] = 'extract'; }
        if ($state['phase'] === 'cloud') mozzy_assistance_restore_source_with($state['cloud_provider'] ?? 'google_drive',function()use(&$state){mozzy_assistance_cloud_step($state);},$state['cloud_folder']);
        elseif ($state['phase'] === 'extract') mozzy_assistance_import_extract_step($state);
        elseif ($state['phase'] === 'manifest') mozzy_assistance_import_manifest_step($state);
        elseif ($state['phase'] === 'verify') mozzy_assistance_import_verify_step($state);
        elseif ($state['phase'] === 'stage') { mozzy_assistance_set_stage_step($state['preview']); if ($state['preview']['phase'] === 'set_files') $state['phase'] = 'paths'; }
        elseif ($state['phase'] === 'paths') mozzy_assistance_import_paths_step($state);
        elseif ($state['phase'] === 'database') mozzy_assistance_import_database_step($state);

        $state['timings'][$phase]=($state['timings'][$phase] ?? 0)+microtime(true)-$started;
        mozzy_assistance_import_save($state);
        if (! in_array($state['phase'], ['upload','cloud','extract'], true)) {
            foreach (array_merge(glob($import_directory.'/upload-*') ?: [], glob($import_directory.'/unpack-*') ?: []) as $temporary) if (is_file($temporary) && ! is_link($temporary)) wp_delete_file($temporary);
        }
        if (microtime(true)>=$deadline) break;
    }
}
function mozzy_assistance_import_schedule($id)
{
    if (function_exists('wp_next_scheduled') && !wp_next_scheduled('mozzy_assistance_import_process',[$id])) wp_schedule_single_event(time()+1,'mozzy_assistance_import_process',[$id]);
}
// Cron and the browser share one filesystem lock and atomic checkpoints.
add_action('mozzy_assistance_import_process',function($id){
    $lock=null;
    try {
        $directory=mozzy_assistance_import_directory($id);
        if (is_link($directory) || !is_dir($directory)) return;
        $lock=fopen($directory.'/lock','c+b');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { mozzy_assistance_import_schedule($id); return; }
        $state=mozzy_assistance_import_load($id,true);
        if (in_array($state['phase'],['upload','ready','started','error'],true) || !empty($state['prepare_error'])) return;
        try { mozzy_assistance_import_prepare_batch($state); }
        catch(Throwable $error) { $state['prepare_error']=sanitize_text_field($error->getMessage()); mozzy_assistance_import_save($state); return; }
        if ($state['phase']!=='ready') mozzy_assistance_import_schedule($id);
    } catch(Throwable $error) { /* An expired or discarded import cannot be resumed by cron. */ }
    finally { if($lock){flock($lock,LOCK_UN);fclose($lock);} }
},10,1);

add_action('wp_ajax_mozzy_assistance_import', function () {
    if (! current_user_can('manage_options') || ! mozzy_assistance_access_allowed('restore')) wp_send_json_error(['message'=>'Restore & Migrate permission is required.'], 403);
    check_ajax_referer('mozzy_assistance_import', 'nonce');
    $operation = sanitize_key(wp_unslash($_POST['operation'] ?? ''));
    $lock = null; $state = null;
    try {
        if ($operation === 'provider_info') wp_send_json_success(mozzy_assistance_restore_source_info(mozzy_assistance_restore_provider($_POST['provider'] ?? '')));
        if ($operation === 'source_save') wp_send_json_success(mozzy_assistance_restore_source_settings(mozzy_assistance_restore_provider($_POST['provider'] ?? ''),array_map('wp_unslash',(array)($_POST['settings'] ?? []))));
        if ($operation === 'source_folders') wp_send_json_success(mozzy_assistance_restore_source_folders(mozzy_assistance_restore_provider($_POST['provider'] ?? ''),wp_unslash($_POST['prefix'] ?? '')));
        if ($operation === 'restore_status') wp_send_json_success(mozzy_assistance_import_restore_progress());
        if ($operation === 'cloud_catalog') {
            $provider=mozzy_assistance_restore_provider($_POST['provider'] ?? 'google_drive');$folder=trim(wp_unslash($_POST['folder'] ?? ''));
            $result=mozzy_assistance_restore_source_with($provider,function()use($provider,$folder){return $provider==='google_drive'?mozzy_assistance_cloud_catalog($folder):mozzy_assistance_restore_object_catalog($provider,$folder);},$folder);
            wp_send_json_success($result);
        }
        if ($operation === 'cloud_create') {
            $state = mozzy_assistance_cloud_create(sanitize_text_field(wp_unslash($_POST['backup'] ?? '')), wp_unslash($_POST['recovery_key'] ?? ''));
            mozzy_assistance_import_automatic_consent($state,wp_unslash($_POST['replace_target'] ?? ''));
            mozzy_assistance_import_schedule($state['id']);
            wp_send_json_success(['session'=>$state['id'], 'phase'=>'cloud']);
        }
        if ($operation === 'create') {
            $state = mozzy_assistance_import_create(sanitize_key(wp_unslash($_POST['mode'] ?? '')), wp_unslash($_POST['recovery_key'] ?? ''));
            mozzy_assistance_import_automatic_consent($state,wp_unslash($_POST['replace_target'] ?? ''));
            wp_send_json_success(['session'=>$state['id'], 'phase'=>'upload']);
        }
        $id = sanitize_text_field(wp_unslash($_POST['session'] ?? ''));
        $import_directory = mozzy_assistance_import_directory($id);
        if (! is_dir($import_directory) || is_link($import_directory)) throw new RuntimeException('The import session is unavailable.');
        $lock = fopen($import_directory.'/lock', 'c+b');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (in_array($operation,['prepare','status'],true)) {
                $waiting=mozzy_assistance_import_load($id);
                if (!empty($waiting['prepare_error'])) throw new RuntimeException($waiting['prepare_error']);
                $summary=mozzy_assistance_import_summary($waiting); $summary['worker_busy']=true; wp_send_json_success($summary);
            }
            throw new RuntimeException('Another import request is running. Retry in a moment.');
        }
        $state = mozzy_assistance_import_load($id);
        if ($operation === 'chunk') {
            $chunk = $_FILES['chunk'] ?? null;
            if (! is_array($chunk) || ($chunk['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ! is_uploaded_file($chunk['tmp_name'])) throw new RuntimeException('The upload chunk was rejected by the host.');
            $offset = mozzy_assistance_import_chunk($state, wp_unslash($_POST['filename'] ?? ''), (int) ($_POST['total'] ?? 0), (int) ($_POST['offset'] ?? -1), $chunk['tmp_name']);
            $result = ['offset'=>$offset];
        } elseif ($operation === 'status') {
            if (!empty($state['prepare_error'])) throw new RuntimeException($state['prepare_error']);
            $result = mozzy_assistance_import_summary($state);
            $result['mode'] = $state['mode'];
            $result['files'] = array_values(array_map(function ($file) { return ['name'=>$file['name'], 'total'=>$file['total'], 'offset'=>$file['offset']]; }, $state['files']));
        } elseif ($operation === 'prepare') {
            unset($state['prepare_error']);
            mozzy_assistance_import_prepare_batch($state);
            if ($state['phase']!=='ready') mozzy_assistance_import_schedule($id);
            $result = mozzy_assistance_import_summary($state);
        } elseif ($operation === 'restore') {
            $token=mozzy_assistance_import_start_restore($state, trim(wp_unslash($_POST['confirmation'] ?? '')));
            $result = ['started'=>true, 'progress_token'=>$token, 'url'=>admin_url('admin.php?page=geckada-restore')];
        } elseif ($operation === 'discard') {
            if ($state['phase'] === 'started') throw new RuntimeException('A restore already uses this import.');
            mozzy_assistance_import_cleanup($state); $result = ['discarded'=>true];
        } else throw new RuntimeException('Unknown import operation.');
    } catch (Throwable $error) { $result = ['error'=>sanitize_text_field($error->getMessage())]; }
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    if (isset($result['error'])) wp_send_json_error(['message'=>$result['error']], 400);
    wp_send_json_success($result);
});

add_action('mozzy_assistance_import_cleanup', function () {
    $active = mozzy_assistance_restore_job();
    foreach (glob(mozzy_assistance_backup_directory().'/.import-*/state.json') ?: [] as $path) {
        if (is_link($path) || is_link(dirname($path))) continue;
        $state = json_decode(file_get_contents($path), true);
        if (! is_array($state) || ! preg_match('/^[A-Za-z0-9]{20}$/D', $state['id'] ?? '') || dirname($path) !== mozzy_assistance_import_directory($state['id']) || ($active['import_session'] ?? '') === $state['id']) continue;
        if (time() - ($state['updated_at'] ?? time()) > DAY_IN_SECONDS) mozzy_assistance_import_cleanup($state);
    }
    if (glob(mozzy_assistance_backup_directory().'/.import-*/state.json')) wp_schedule_single_event(time() + DAY_IN_SECONDS, 'mozzy_assistance_import_cleanup');
});

function mozzy_assistance_import_render() { mozzy_assistance_restore_wizard_render(); }
function mozzy_assistance_render_restore_page()
{
    if (!mozzy_assistance_access_allowed('restore')) return;
    ?><div class="wrap mozzy-assistance-admin mozzy-restore-page"><div class="mozzy-assistance-shell mozzy-tool-shell"><div class="mozzy-tool-brand-heading"><span class="mozzy-assistance-mark" aria-hidden="true"><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/geckada-icon.webp'); ?>" alt="" width="36" height="36"></span><div><span class="mozzy-backups-brand-label">Geckada</span><h1>Restore &amp; Migrate</h1></div></div><hr class="wp-header-end"><?php mozzy_assistance_restore_wizard_render(); ?></div></div><?php
}

function mozzy_assistance_import_automatic_consent(&$state,$target)
{
    if ($target==='') return;
    if (!is_string($target)||!hash_equals($state['target_url'],$target)) throw new RuntimeException('The website to replace does not match this destination.');
    $state['automatic_restore']=true;$state['approved_at']=time();mozzy_assistance_import_save($state);
}

require_once __DIR__.'/cloud.php';
require_once __DIR__.'/restore-sources.php';
require_once __DIR__.'/restore-wizard.php';

// A short-lived, read-only progress capability survives replacement of the user tables.
function mozzy_assistance_import_restore_progress()
{
    $job=mozzy_assistance_restore_job();$pending=(array)get_option('mozzy_assistance_restore_request',[]);$status=(array)get_option('mozzy_assistance_restore_status',[]);
    $active=is_array($job)||in_array($pending['state']??'', ['awaiting_prebackup','restoring'],true);
    return ['connection_state'=>$status['connection_state']??'pending','connection_message'=>$status['connection_message']??'','active'=>$active,'state'=>$status['state']??'preparing','message'=>$status['message']??'Creating a safety backup…','phase'=>$job['phase']??($active?'safety_backup':'complete'),'progress'=>$job?mozzy_assistance_restore_progress($job):(int)($status['progress']??0)];
}
function mozzy_assistance_import_poll()
{
    $grant=(array)get_option('mozzy_assistance_restore_poll',[]);$token=wp_unslash($_POST['progress_token']??'');
    if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)||($grant['expires']??0)<time()||!hash_equals($grant['hash']??'',hash('sha256',$token)))wp_send_json_error(['message'=>'Sign in to view restoration progress.'],403);
    $job=mozzy_assistance_restore_job();$pending=(array)get_option('mozzy_assistance_restore_request',[]);$status=(array)get_option('mozzy_assistance_restore_status',[]);
    $source=$job['source_filename']??$pending['source_filename']??$status['source_filename']??'';
    if(!hash_equals($grant['source_filename']??'', $source))wp_send_json_error(['message'=>'This restoration progress session has ended.'],403);
    wp_send_json_success(mozzy_assistance_import_restore_progress());
}
add_action('wp_ajax_mozzy_assistance_restore_progress','mozzy_assistance_import_poll');
add_action('wp_ajax_nopriv_mozzy_assistance_restore_progress','mozzy_assistance_import_poll');

// Replaced user tables can expire the old login; the restore panel reports this at completion.
add_action('admin_enqueue_scripts', function () {
    if (($_GET['page'] ?? '') === 'geckada-restore') wp_dequeue_script('wp-auth-check');
}, 100);
