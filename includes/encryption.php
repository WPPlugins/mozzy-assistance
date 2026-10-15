<?php
/**
 * Authenticated, resumable backup encryption and offline recovery-key handling.
 */
defined('ABSPATH') || exit;
require_once __DIR__.'/zip.php';

// Native streams are required for resumable authenticated encryption of large archives.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_chmod
// Exception messages are internal cryptographic failures and are escaped when rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

define('MOZZY_ASSISTANCE_ENCRYPTION_MAGIC', "MOZZYENC1\n");

function mozzy_assistance_encryption_available()
{
    return function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
        && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')
        && function_exists('sodium_crypto_generichash');
}

function mozzy_assistance_encryption_keyring()
{
    $keyring = wp_parse_args((array) get_option('mozzy_assistance_backup_keyring', []), [
        'current' => '',
        'keys' => [],
    ]);
    $keyring['keys'] = is_array($keyring['keys']) ? $keyring['keys'] : [];

    return $keyring;
}

function mozzy_assistance_encryption_key_id($key)
{
    return substr(hash('sha256', $key), 0, 24);
}

function mozzy_assistance_encryption_key($key_id = '')
{
    $keyring = mozzy_assistance_encryption_keyring();
    $key_id = $key_id !== '' ? sanitize_key($key_id) : sanitize_key($keyring['current']);
    $encoded = isset($keyring['keys'][$key_id]['encrypted_key']) ? mozzy_assistance_backup_decrypt($keyring['keys'][$key_id]['encrypted_key']) : '';
    $key = base64_decode($encoded, true);

    return is_string($key) && strlen($key) === 32
        ? $key
        : new WP_Error('mozzy_encryption_key_missing', 'The required Geckada recovery key is not installed. Import its recovery-key file before restoring this archive.');
}

function mozzy_assistance_encryption_store_key($key, $created_at = null, $make_current = true)
{
    if (! is_string($key) || strlen($key) !== 32) {
        return new WP_Error('mozzy_encryption_key_invalid', 'The recovery key has an invalid length.');
    }
    $encrypted = mozzy_assistance_backup_encrypt(base64_encode($key));
    if (is_wp_error($encrypted)) {
        return $encrypted;
    }
    $keyring = mozzy_assistance_encryption_keyring();
    $key_id = mozzy_assistance_encryption_key_id($key);
    $keyring['keys'][$key_id] = [
        'encrypted_key' => $encrypted,
        'created_at' => $created_at ? (int) $created_at : time(),
    ];
    if ($make_current || empty($keyring['current'])) {
        $keyring['current'] = $key_id;
    }
    update_option('mozzy_assistance_backup_keyring', $keyring, false);

    return $key_id;
}

function mozzy_assistance_encryption_recovery_file($key_id)
{
    $key = mozzy_assistance_encryption_key($key_id);
    if (is_wp_error($key)) {
        return $key;
    }
    $keyring = mozzy_assistance_encryption_keyring();

    return wp_json_encode([
        'format' => 'mozzy-assistance-recovery-key',
        'version' => 1,
        'site_host' => strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST)),
        'key_id' => sanitize_key($key_id),
        'key' => base64_encode($key),
        'created_at' => gmdate('c', (int) ($keyring['keys'][$key_id]['created_at'] ?? time())),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

function mozzy_assistance_encryption_derive_key($master_key, $salt)
{
    return sodium_crypto_generichash('mozzy-assistance-backup-v1'.$salt, $master_key, 32);
}

function mozzy_assistance_encryption_nonce($prefix, $index)
{
    return $prefix.pack('N2', 0, (int) $index);
}

function mozzy_assistance_encryption_read_exact($handle, $length)
{
    $data = '';
    while (strlen($data) < $length && ! feof($handle)) {
        $chunk = fread($handle, $length - strlen($data));
        if (! is_string($chunk) || $chunk === '') {
            break;
        }
        $data .= $chunk;
    }

    return strlen($data) === $length ? $data : false;
}

function mozzy_assistance_encryption_header($path, $require_key = true, $migration_source_host = '')
{
    $handle = fopen($path, 'rb');
    if (! is_resource($handle)) {
        return new WP_Error('mozzy_encryption_read', 'The encrypted backup could not be opened.');
    }
    $magic = mozzy_assistance_encryption_read_exact($handle, strlen(MOZZY_ASSISTANCE_ENCRYPTION_MAGIC));
    $length_bytes = mozzy_assistance_encryption_read_exact($handle, 4);
    $length_data = is_string($length_bytes) ? unpack('Nlength', $length_bytes) : false;
    $length = is_array($length_data) ? (int) $length_data['length'] : 0;
    if ($magic !== MOZZY_ASSISTANCE_ENCRYPTION_MAGIC || $length < 50 || $length > 65536) {
        fclose($handle);

        return new WP_Error('mozzy_encryption_format', 'This is not a supported Geckada encrypted backup.');
    }
    $header_json = mozzy_assistance_encryption_read_exact($handle, $length);
    $header = is_string($header_json) ? json_decode($header_json, true) : null;
    $data_offset = ftell($handle);
    fclose($handle);
    $required = ['format', 'version', 'algorithm', 'key_id', 'salt', 'nonce_prefix', 'chunk_size', 'plaintext_size', 'plaintext_sha256', 'site_hash'];
    if (! is_array($header) || array_diff($required, array_keys($header)) !== []
        || $header['format'] !== 'mozzy-encrypted-backup' || (int) $header['version'] !== 1
        || $header['algorithm'] !== 'xchacha20poly1305-chunks'
        || ! preg_match('/^[a-f0-9]{64}$/i', (string) $header['plaintext_sha256'])
        || (int) $header['chunk_size'] < 1024 || (int) $header['chunk_size'] > 16 * 1024 * 1024
        || (int) $header['plaintext_size'] < 1) {
        return new WP_Error('mozzy_encryption_header', 'The encrypted backup header is incomplete or invalid.');
    }
    $salt = base64_decode((string) $header['salt'], true);
    $nonce_prefix = base64_decode((string) $header['nonce_prefix'], true);
    if (! is_string($salt) || strlen($salt) !== 16 || ! is_string($nonce_prefix) || strlen($nonce_prefix) !== 16) {
        return new WP_Error('mozzy_encryption_header', 'The encrypted backup contains invalid cryptographic parameters.');
    }
    $site_hash = hash('sha256', $migration_source_host !== '' ? strtolower($migration_source_host) : strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST)));
    if (! hash_equals($site_hash, (string) $header['site_hash'])) {
        return new WP_Error('mozzy_encryption_site', 'This encrypted backup belongs to a different website.');
    }
    if ($require_key) {
        $key = mozzy_assistance_encryption_key((string) $header['key_id']);
        if (is_wp_error($key)) {
            return $key;
        }
    }

    return [
        'header' => $header,
        'header_json' => $header_json,
        'data_offset' => $data_offset,
        'salt' => $salt,
        'nonce_prefix' => $nonce_prefix,
    ];
}

function mozzy_assistance_archive_encrypt_step(&$job)
{
    if (! mozzy_assistance_encryption_available()) {
        throw new RuntimeException('PHP sodium support is required for encrypted backups.');
    }
    $master_key = mozzy_assistance_encryption_key($job['encryption_key_id'] ?? '');
    if (is_wp_error($master_key)) {
        throw new RuntimeException($master_key->get_error_message());
    }
    $plaintext_size = filesize($job['zip_path']);
    if (! is_int($plaintext_size) || $plaintext_size < 1) {
        throw new RuntimeException('The verified plaintext archive is unavailable for encryption.');
    }
    if (empty($job['encryption_header_json'])) {
        $available_bytes = @disk_free_space(dirname($job['encrypted_path']));
        if (is_numeric($available_bytes) && $available_bytes < $plaintext_size + 20 * 1024 * 1024) {
            throw new RuntimeException('Protected backup storage does not have enough free space to encrypt this archive safely.');
        }
        try {
            $salt = random_bytes(16);
            $nonce_prefix = random_bytes(16);
        } catch (Exception $exception) {
            throw new RuntimeException('Secure encryption parameters could not be generated.');
        }
        $header = [
            'format' => 'mozzy-encrypted-backup',
            'version' => 1,
            'algorithm' => 'xchacha20poly1305-chunks',
            'key_id' => sanitize_key($job['encryption_key_id']),
            'salt' => base64_encode($salt),
            'nonce_prefix' => base64_encode($nonce_prefix),
            'chunk_size' => 2 * 1024 * 1024,
            'plaintext_size' => $plaintext_size,
            'plaintext_sha256' => $job['plaintext_sha256'],
            'site_hash' => hash('sha256', strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST))),
            'created_at' => gmdate('c', (int) $job['started_at']),
            'original_name' => preg_replace('/\.mzb$/i', '.zip', $job['filename']),
        ];
        $header_json = wp_json_encode($header, JSON_UNESCAPED_SLASHES);
        if (! is_string($header_json) || strlen($header_json) > 65536) {
            throw new RuntimeException('The encrypted backup header could not be created.');
        }
        $prefix = MOZZY_ASSISTANCE_ENCRYPTION_MAGIC.pack('N', strlen($header_json)).$header_json;
        if (file_put_contents($job['encrypted_path'], $prefix, LOCK_EX) !== strlen($prefix)) {
            throw new RuntimeException('The encrypted archive could not be initialized.');
        }
        @chmod($job['encrypted_path'], 0600);
        $job['encryption_header_json'] = $header_json;
        $job['encryption_salt'] = $header['salt'];
        $job['encryption_nonce_prefix'] = $header['nonce_prefix'];
        $job['encrypt_input_offset'] = 0;
        $job['encrypt_output_bytes'] = strlen($prefix);
        $job['encrypt_chunk_index'] = 0;
    }

    $salt = base64_decode($job['encryption_salt'], true);
    $nonce_prefix = base64_decode($job['encryption_nonce_prefix'], true);
    $data_key = mozzy_assistance_encryption_derive_key($master_key, $salt);
    $source = fopen($job['zip_path'], 'rb');
    $target = fopen($job['encrypted_path'], 'c+b');
    if (! is_resource($source) || ! is_resource($target)
        || fseek($source, (int) $job['encrypt_input_offset']) !== 0
        || ! ftruncate($target, (int) $job['encrypt_output_bytes'])
        || fseek($target, 0, SEEK_END) !== 0) {
        is_resource($source) && fclose($source);
        is_resource($target) && fclose($target);
        throw new RuntimeException('The encrypted backup checkpoint could not be resumed.');
    }
    $processed = 0;
    while ($processed < 4 && ! feof($source)) {
        $plaintext = fread($source, 2 * 1024 * 1024);
        if (! is_string($plaintext) || ($plaintext === '' && ! feof($source))) {
            fclose($source);
            fclose($target);
            throw new RuntimeException('The plaintext archive could not be read during encryption.');
        }
        if ($plaintext === '') {
            break;
        }
        $index = (int) $job['encrypt_chunk_index'];
        $nonce = mozzy_assistance_encryption_nonce($nonce_prefix, $index);
        $associated = hash('sha256', $job['encryption_header_json'], true).pack('N', $index);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $associated, $nonce, $data_key);
        $verified = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $associated, $nonce, $data_key);
        if (! is_string($verified) || ! hash_equals($plaintext, $verified)) {
            fclose($source);
            fclose($target);
            throw new RuntimeException('An encrypted backup chunk failed immediate authentication.');
        }
        $frame = pack('N', strlen($ciphertext)).$ciphertext;
        if (fwrite($target, $frame) !== strlen($frame)) {
            fclose($source);
            fclose($target);
            throw new RuntimeException('An encrypted backup chunk could not be written.');
        }
        $job['encrypt_input_offset'] += strlen($plaintext);
        $job['encrypt_output_bytes'] += strlen($frame);
        $job['encrypt_chunk_index']++;
        $processed++;
    }
    fflush($target);
    fclose($source);
    fclose($target);
    sodium_memzero($data_key);
    sodium_memzero($master_key);

    if ((int) $job['encrypt_input_offset'] >= $plaintext_size) {
        $job['sha256'] = hash_file('sha256', $job['encrypted_path']);
        if (! is_string($job['sha256'])) {
            throw new RuntimeException('The encrypted backup checksum could not be calculated.');
        }
        if (empty($job['keep_plaintext'])) { wp_delete_file($job['zip_path']); }
        $job['phase'] = 'upload';
    }
}

function mozzy_assistance_archive_decrypt_step(&$job)
{
    if (! mozzy_assistance_encryption_available()) {
        throw new RuntimeException('PHP sodium support is required to restore this encrypted backup.');
    }
    $inspection = mozzy_assistance_encryption_header($job['source_path'], true, $job['migration_source_host'] ?? '');
    if (is_wp_error($inspection)) {
        throw new RuntimeException($inspection->get_error_message());
    }
    $header = $inspection['header'];
    $master_key = mozzy_assistance_encryption_key($header['key_id']);
    if (is_wp_error($master_key)) {
        throw new RuntimeException($master_key->get_error_message());
    }
    $data_key = mozzy_assistance_encryption_derive_key($master_key, $inspection['salt']);
    if (! isset($job['decrypt_encrypted_offset'])) {
        $available_bytes = @disk_free_space(dirname($job['decrypted_path']));
        if (is_numeric($available_bytes) && $available_bytes < (int) $header['plaintext_size'] + 20 * 1024 * 1024) {
            throw new RuntimeException('Protected backup storage does not have enough free space to decrypt this archive safely.');
        }
        $job['decrypt_encrypted_offset'] = $inspection['data_offset'];
        $job['decrypt_plaintext_bytes'] = 0;
        $job['decrypt_chunk_index'] = 0;
    }
    $source = fopen($job['source_path'], 'rb');
    $target = fopen($job['decrypted_path'], 'c+b');
    if (! is_resource($source) || ! is_resource($target)
        || fseek($source, (int) $job['decrypt_encrypted_offset']) !== 0
        || ! ftruncate($target, (int) $job['decrypt_plaintext_bytes'])
        || fseek($target, 0, SEEK_END) !== 0) {
        is_resource($source) && fclose($source);
        is_resource($target) && fclose($target);
        throw new RuntimeException('The encrypted restore checkpoint could not be resumed.');
    }
    $processed = 0;
    $source_size = filesize($job['source_path']);
    while ($processed < 4 && (int) $job['decrypt_encrypted_offset'] < $source_size) {
        $length_bytes = mozzy_assistance_encryption_read_exact($source, 4);
        $length_data = is_string($length_bytes) ? unpack('Nlength', $length_bytes) : false;
        $length = is_array($length_data) ? (int) $length_data['length'] : 0;
        if ($length < 17 || $length > (int) $header['chunk_size'] + 16) {
            fclose($source);
            fclose($target);
            throw new RuntimeException('The encrypted backup contains an invalid chunk frame.');
        }
        $ciphertext = mozzy_assistance_encryption_read_exact($source, $length);
        if (! is_string($ciphertext)) {
            fclose($source);
            fclose($target);
            throw new RuntimeException('The encrypted backup ended inside a chunk frame.');
        }
        $index = (int) $job['decrypt_chunk_index'];
        $nonce = mozzy_assistance_encryption_nonce($inspection['nonce_prefix'], $index);
        $associated = hash('sha256', $inspection['header_json'], true).pack('N', $index);
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $associated, $nonce, $data_key);
        if (! is_string($plaintext) || fwrite($target, $plaintext) !== strlen($plaintext)) {
            fclose($source);
            fclose($target);
            throw new RuntimeException('An encrypted backup chunk failed authentication or could not be staged.');
        }
        $job['decrypt_encrypted_offset'] += 4 + $length;
        $job['decrypt_plaintext_bytes'] += strlen($plaintext);
        $job['decrypt_chunk_index']++;
        $processed++;
    }
    fflush($target);
    fclose($source);
    fclose($target);
    sodium_memzero($data_key);
    sodium_memzero($master_key);

    if ((int) $job['decrypt_encrypted_offset'] >= $source_size) {
        if ((int) $job['decrypt_plaintext_bytes'] !== (int) $header['plaintext_size']
            || ! hash_equals((string) $header['plaintext_sha256'], (string) hash_file('sha256', $job['decrypted_path']))) {
            throw new RuntimeException('The decrypted archive failed its size or SHA-256 verification.');
        }
        $zip = mozzy_assistance_zip_archive();
        if ($zip->open($job['decrypted_path'], MOZZY_ZIP_CHECKCONS) !== true || $zip->locateName('mozzy-backup.json') === false) {
            throw new RuntimeException('The decrypted archive failed its ZIP integrity check.');
        }
        $manifest = json_decode((string) $zip->getFromName('mozzy-backup.json'), true);
        $source_host = is_array($manifest) ? wp_parse_url($manifest['site_url'] ?? '', PHP_URL_HOST) : null;
        $current_host = $job['migration_source_host'] ?? wp_parse_url(home_url('/'), PHP_URL_HOST);
        if ($current_host === '') $current_host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        if (! is_string($source_host) || ! is_string($current_host) || strtolower($source_host) !== strtolower($current_host)) {
            $zip->close();
            throw new RuntimeException('The decrypted archive belongs to a different website.');
        }
        if (($manifest['format'] ?? '') === 'mozzy-backup-part' && isset($job['id'])) { $zip->close(); throw new RuntimeException('Select the encrypted backup set manifest, not an individual part.'); }
        $database_index = $zip->locateName('database.sql');
        $database_stat = $database_index !== false ? $zip->statIndex($database_index) : false;
        $job['source_path'] = $job['decrypted_path'];
        $job['database_present'] = $database_index !== false;
        $job['database_uncompressed_size'] = is_array($database_stat) ? (int) ($database_stat['size'] ?? 0) : 0;
        $job['zip_entries'] = $zip->numFiles;
        $zip->close();
        @chmod($job['decrypted_path'], 0600);
        $job['phase'] = $job['database_present'] ? 'staging' : 'files';
        if (function_exists('mozzy_assistance_set_bootstrap_restore') && ($manifest['format'] ?? '') === 'mozzy-backup-set' && isset($job['id'])) { mozzy_assistance_set_bootstrap_restore($job, $manifest); }
    }
}

add_action('admin_post_mozzy_assistance_encryption_generate', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage backup encryption.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_encryption_generate');
    if (! mozzy_assistance_encryption_available()) {
        wp_die(esc_html__('PHP sodium support is required for backup encryption.', 'mozzy-assistance'));
    }
    try {
        $key = random_bytes(32);
    } catch (Exception $exception) {
        wp_die(esc_html__('A secure recovery key could not be generated.', 'mozzy-assistance'));
    }
    $key_id = mozzy_assistance_encryption_store_key($key, time(), true);
    if (function_exists('sodium_memzero')) {
        sodium_memzero($key);
    }
    if (is_wp_error($key_id)) {
        wp_die(esc_html($key_id->get_error_message()));
    }
    $contents = mozzy_assistance_encryption_recovery_file($key_id);
    if (is_wp_error($contents)) {
        wp_die(esc_html($contents->get_error_message()));
    }
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="mozzy-recovery-key-'.$key_id.'.json"');
    header('X-Content-Type-Options: nosniff');
    // Raw JSON is the intentionally downloaded recovery-key document.
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    echo $contents;
    exit;
});

add_action('admin_post_mozzy_assistance_encryption_export', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to export backup recovery keys.', 'mozzy-assistance'));
    }
    $key_id = isset($_GET['key']) ? sanitize_key(wp_unslash($_GET['key'])) : '';
    check_admin_referer('mozzy_assistance_encryption_export_'.$key_id);
    $contents = mozzy_assistance_encryption_recovery_file($key_id);
    if (is_wp_error($contents)) {
        wp_die(esc_html($contents->get_error_message()));
    }
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="mozzy-recovery-key-'.$key_id.'.json"');
    header('X-Content-Type-Options: nosniff');
    // Raw JSON is the intentionally downloaded recovery-key document.
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    echo $contents;
    exit;
});

add_action('admin_post_mozzy_assistance_encryption_import', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to import backup recovery keys.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_encryption_import');
    // The uploaded file is validated by PHP upload status, size, origin, schema, site, and key hash below.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $upload = $_FILES['recovery_key_file'] ?? null;
    if (! is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int) ($upload['size'] ?? 0) > 16384 || ! is_uploaded_file($upload['tmp_name'])) {
        if (isset($_POST['modal_request'])) wp_send_json_error(['message' => 'Select a valid Geckada recovery-key file smaller than 16 KB.'], 400);
        mozzy_assistance_set_notice('error', 'Select a valid Geckada recovery-key file smaller than 16 KB.');
        mozzy_assistance_backup_redirect();
    }
    $payload = json_decode((string) file_get_contents($upload['tmp_name']), true);
    $current_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $key = is_array($payload) ? base64_decode((string) ($payload['key'] ?? ''), true) : false;
    if (! is_array($payload) || ($payload['format'] ?? '') !== 'mozzy-assistance-recovery-key' || (int) ($payload['version'] ?? 0) !== 1
        || strtolower((string) ($payload['site_host'] ?? '')) !== $current_host || ! is_string($key) || strlen($key) !== 32
        || ! hash_equals((string) ($payload['key_id'] ?? ''), mozzy_assistance_encryption_key_id($key))) {
        if (isset($_POST['modal_request'])) wp_send_json_error(['message' => 'The recovery-key file is invalid or belongs to a different website.'], 400);
        mozzy_assistance_set_notice('error', 'The recovery-key file is invalid or belongs to a different website.');
        mozzy_assistance_backup_redirect();
    }
    $created_at = ! empty($payload['created_at']) ? strtotime($payload['created_at']) : time();
    $stored = mozzy_assistance_encryption_store_key($key, $created_at ?: time(), false);
    if (function_exists('sodium_memzero')) {
        sodium_memzero($key);
    }
    if (isset($_POST['modal_request'])) {
        if (is_wp_error($stored)) wp_send_json_error(['message' => $stored->get_error_message()], 400);
        wp_send_json_success(['message' => 'Recovery key imported. You can now enable encryption.']);
    }
    mozzy_assistance_set_notice(is_wp_error($stored) ? 'error' : 'success', is_wp_error($stored) ? $stored->get_error_message() : 'Recovery key imported and available for encrypted restores.');
    mozzy_assistance_backup_redirect();
});

function mozzy_assistance_encryption_render()
{
    if (!mozzy_assistance_access_allowed('owner')) return;
    $keyring = mozzy_assistance_encryption_keyring();
    $available = mozzy_assistance_encryption_available();
    ?>
    <dialog id="mozzy-encryption-dialog" class="mozzy-assistance-restore-dialog mozzy-encryption-dialog" aria-labelledby="mozzy-encryption-title" data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_encryption_toggle')); ?>" data-ready="<?php echo !empty($keyring['current']) && $available ? 'yes' : 'no'; ?>">
    <div class="mozzy-assistance-encryption">
        <h2 id="mozzy-encryption-title">Protect your backups</h2>
        <p>Keep a recovery key somewhere safe so you can restore your encrypted backups. Encryption protects both local and cloud copies. Existing backups stay unchanged.</p>
        <div class="mozzy-assistance-backup-actions">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_encryption_generate"><?php wp_nonce_field('mozzy_assistance_encryption_generate'); ?><button class="button button-secondary" type="submit" <?php disabled(! $available); ?>><?php echo empty($keyring['current']) ? 'Generate &amp; download key' : 'Rotate and download new key'; ?></button></form>
            <details class="mozzy-encryption-import"><summary>Import an existing key</summary><form class="mozzy-assistance-key-import" method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_encryption_import"><?php wp_nonce_field('mozzy_assistance_encryption_import'); ?><input type="file" aria-label="Choose a recovery key JSON file" name="recovery_key_file" accept="application/json,.json" required><button class="button button-secondary" type="submit">Import recovery key</button></form></details>
        </div>
        <?php if (! $available) { ?><p><strong>Encryption unavailable:</strong> enable the PHP sodium extension. Geckada will not use a weaker fallback.</p><?php } ?>
        <?php if ($keyring['keys'] !== []) { ?><p><small><?php echo esc_html(count($keyring['keys'])); ?> recovery key<?php echo count($keyring['keys']) === 1 ? '' : 's'; ?> retained for rotation compatibility.</small></p><div class="mozzy-assistance-backup-actions"><?php foreach ($keyring['keys'] as $key_id => $entry) {
            $url = wp_nonce_url(add_query_arg(['action' => 'mozzy_assistance_encryption_export', 'key' => $key_id], admin_url('admin-post.php')), 'mozzy_assistance_encryption_export_'.$key_id); ?><a class="button button-small" href="<?php echo esc_url($url); ?>">Download <?php echo esc_html(substr($key_id, 0, 8)); ?><?php echo $keyring['current'] === $key_id ? ' · current' : ''; ?></a><?php } ?></div><?php } ?>
        <p data-encryption-feedback role="status"></p>
        <div class="mozzy-encryption-modal-actions"><button type="button" class="button" data-encryption-close autofocus>Cancel</button><button type="button" class="button mozzy-action-disconnect" data-encryption-disable>Turn encryption off</button><button type="button" class="button button-primary" data-encryption-enable <?php disabled(empty($keyring['current']) || !$available); ?>>Enable encryption</button></div>
    </div>
    </dialog>
    <?php
}

add_action('wp_ajax_mozzy_encryption_toggle', function () {
    if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Not allowed.'], 403);
    check_ajax_referer('mozzy_encryption_toggle', 'nonce');
    $enabled = isset($_POST['enabled']) && sanitize_key(wp_unslash($_POST['enabled'])) === 'yes';
    if ($enabled && (!mozzy_assistance_encryption_available() || is_wp_error(mozzy_assistance_encryption_key()))) wp_send_json_error(['message' => 'Generate or import a recovery key before enabling encryption.'], 400);
    mozzy_assistance_backup_update_settings(['encryption' => $enabled ? 'yes' : 'no']);
    wp_send_json_success(['enabled' => $enabled]);
});
