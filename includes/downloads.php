<?php
/** Authenticated, uncompressed ZIP64 download wrappers for immutable backup parts. */
defined('ABSPATH') || exit;
// Streaming wrappers require bounded reads and partial writes; WP_Filesystem only offers whole-file operations.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fread
function mozzy_assistance_bundle_u64($value) { return pack('V2', $value & 0xffffffff, intdiv($value, 4294967296)); }
function mozzy_assistance_bundle_write($out, $data) {
    $length = strlen($data); $written = 0;
    while ($written < $length) { $n = fwrite($out, substr($data, $written)); if (!$n) throw new RuntimeException('Download stream interrupted.'); $written += $n; }
}
function mozzy_assistance_bundle_stream($files, $out) {
    if (PHP_INT_SIZE < 8) throw new RuntimeException('Grouped downloads require 64-bit PHP.');
    $offset = 0; $central = '';
    foreach ($files as $file) {
        $name = basename($file['path']); $size = filesize($file['path']); $start = $offset;
        $extra = pack('vv', 1, 16).mozzy_assistance_bundle_u64($size).mozzy_assistance_bundle_u64($size);
        $header = pack('VvvvvvVVVvv', 0x04034b50, 45, 8, 0, 0, 33, 0, 0xffffffff, 0xffffffff, strlen($name), strlen($extra)).$name.$extra;
        mozzy_assistance_bundle_write($out, $header); $offset += strlen($header);
        $in = fopen($file['path'], 'rb'); if (!$in) throw new RuntimeException('A backup part is unavailable.');
        $crc = hash_init('crc32b'); $sha = hash_init('sha256'); $read = 0;
        try {
            while (!feof($in)) { $chunk = fread($in, 1048576); if ($chunk === false) throw new RuntimeException('A backup part could not be read.'); if ($chunk === '') break; hash_update($crc, $chunk); hash_update($sha, $chunk); mozzy_assistance_bundle_write($out, $chunk); $read += strlen($chunk); }
        } finally { fclose($in); }
        if ($read !== $size || (!empty($file['sha256']) && !hash_equals($file['sha256'], hash_final($sha)))) throw new RuntimeException('A backup part changed during download.');
        $checksum = hexdec(hash_final($crc)); $offset += $read;
        $descriptor = pack('VV', 0x08074b50, $checksum).mozzy_assistance_bundle_u64($size).mozzy_assistance_bundle_u64($size);
        mozzy_assistance_bundle_write($out, $descriptor); $offset += strlen($descriptor);
        $extra = pack('vv', 1, 24).mozzy_assistance_bundle_u64($size).mozzy_assistance_bundle_u64($size).mozzy_assistance_bundle_u64($start);
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 45, 45, 8, 0, 0, 33, $checksum, 0xffffffff, 0xffffffff, strlen($name), strlen($extra), 0, 0, 0, 0, 0xffffffff).$name.$extra;
    }
    mozzy_assistance_bundle_write($out, $central);
    $count = count($files); $end = $offset + strlen($central);
    mozzy_assistance_bundle_write($out, pack('V', 0x06064b50).mozzy_assistance_bundle_u64(44).pack('vvVV',45,45,0,0).mozzy_assistance_bundle_u64($count).mozzy_assistance_bundle_u64($count).mozzy_assistance_bundle_u64(strlen($central)).mozzy_assistance_bundle_u64($offset));
    mozzy_assistance_bundle_write($out, pack('VV',0x07064b50,0).mozzy_assistance_bundle_u64($end).pack('V',1));
    mozzy_assistance_bundle_write($out, pack('VvvvvVVv',0x06054b50,0,0,65535,65535,0xffffffff,0xffffffff,0));
}
function mozzy_assistance_bundle_item($filename) {
    foreach ((array) get_option('mozzy_assistance_backup_history', []) as $item) { if (($item['filename'] ?? '') === $filename && !empty($item['parts'])) return $item; }
    throw new RuntimeException('This backup set is no longer available.');
}
function mozzy_assistance_bundle_files($item, $group) {
    $files = []; $parts = $item['parts'];
    if ($group === 'complete') array_unshift($parts, ['filename'=>$item['filename']]);
    foreach ($parts as $part) {
        if ($group !== 'complete' && ($part['component'] ?? '') !== $group) continue;
        $path = mozzy_assistance_backup_existing_file($part['filename']);
        if (!$path || !is_readable($path) || (isset($part['bytes']) && filesize($path) !== (int) $part['bytes'])) throw new RuntimeException('A required local backup part is unavailable. Check the cloud copy or try again.');
        $files[] = ['path'=>$path, 'sha256'=>$part['sha256'] ?? ''];
    }
    if (!$files) throw new RuntimeException('No files are available in this group.');
    return $files;
}
add_action('wp_ajax_mozzy_assistance_prepare_downloads', function () {
    if (!current_user_can('manage_options')) wp_send_json_error(['message'=>'Administrator access is required.'],403);
    check_ajax_referer('mozzy_assistance_prepare_downloads','nonce');
    $filename = isset($_POST['file']) && is_string($_POST['file']) ? sanitize_file_name(wp_unslash($_POST['file'])) : '';
    try {
        $item = mozzy_assistance_bundle_item($filename); mozzy_assistance_bundle_files($item,'complete');
        $labels = ['complete'=>'Complete backup','database'=>'Database','plugins'=>'Plugins','themes'=>'Themes','uploads'=>'Media','core'=>'WordPress core','other'=>'Other files']; $groups = [];
        foreach ($labels as $key=>$label) {
            if ($key !== 'complete' && !array_filter($item['parts'], function ($part) use ($key) { return ($part['component'] ?? '') === $key; })) continue;
            $groups[] = ['label'=>$label,'url'=>html_entity_decode(wp_nonce_url(add_query_arg(['action'=>'mozzy_assistance_bundle_download','file'=>$filename,'group'=>$key],admin_url('admin-post.php')),'mozzy_bundle_'.$filename.'_'.$key), ENT_QUOTES, 'UTF-8')];
        }
        wp_send_json_success(['groups'=>$groups]);
    } catch (RuntimeException $error) { wp_send_json_error(['message'=>$error->getMessage()],404); }
});
add_action('admin_post_mozzy_assistance_bundle_download', function () {
    if (!current_user_can('manage_options')) wp_die('Administrator access is required.','',['response'=>403]);
    $filename = isset($_GET['file']) && is_string($_GET['file']) ? sanitize_file_name(wp_unslash($_GET['file'])) : '';
    $group = isset($_GET['group']) && is_string($_GET['group']) ? sanitize_key(wp_unslash($_GET['group'])) : '';
    check_admin_referer('mozzy_bundle_'.$filename.'_'.$group);
    try { $item=mozzy_assistance_bundle_item($filename); $files=mozzy_assistance_bundle_files($item,$group); if (PHP_INT_SIZE < 8) throw new RuntimeException('Grouped downloads require 64-bit PHP.'); }
    catch (RuntimeException $error) { wp_die(esc_html($error->getMessage()),'',['response'=>404]); }
    while (ob_get_level()) ob_end_clean();
    nocache_headers(); header('Content-Type: application/zip'); header('X-Content-Type-Options: nosniff');
    $name = sanitize_file_name(preg_replace('/\.(zip|mzb)$/', '', $filename).'-'.$group.'-download.zip');
    header('Content-Disposition: attachment; filename="'.$name.'"');
    $out=fopen('php://output','wb');
    try { mozzy_assistance_bundle_stream($files,$out); } catch (RuntimeException $error) { /* An incomplete ZIP fails validation; never append HTML to its binary stream. */ }
    fclose($out); exit;
});
