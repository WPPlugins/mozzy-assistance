<?php
/**
 * Backblaze B2 and generic S3-compatible backup destinations.
 */
defined('ABSPATH') || exit;

// Native streams keep multipart uploads and resumable downloads out of PHP memory.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fread

function mozzy_assistance_s3_setting_prefix($provider)
{
    return $provider === 'backblaze_b2' ? 'b2_' : 's3_';
}

function mozzy_assistance_s3_config($provider)
{
    $settings = mozzy_assistance_backup_settings();
    $prefix = mozzy_assistance_s3_setting_prefix($provider);
    $path = trim((string) ($settings[$prefix.'path'] ?? 'Geckada Backups'), '/ ');
    $site = sanitize_title((string) wp_parse_url(home_url('/'), PHP_URL_HOST));

    return [
        'provider' => $provider,
        'endpoint' => rtrim((string) ($settings[$prefix.'endpoint'] ?? ''), '/'),
        'region' => trim((string) ($settings[$prefix.'region'] ?? '')),
        'bucket' => trim((string) ($settings[$prefix.'bucket'] ?? '')),
        'path' => $path !== '' ? $path : 'Geckada Backups',
        'object_prefix' => ($GLOBALS['mozzy_restore_provider'] ?? '') === $provider && isset($GLOBALS['mozzy_restore_prefix']) ? $GLOBALS['mozzy_restore_prefix'] : ($path !== '' ? $path : 'Geckada Backups').'/'.$site.'/',
        'access_key' => trim((string) ($settings[$prefix.'access_key'] ?? '')),
        'secret_key' => mozzy_assistance_backup_decrypt($settings[$prefix.'secret_key'] ?? ''),
    ];
}

function mozzy_assistance_s3_connected($provider)
{
    $config = mozzy_assistance_s3_config($provider);

    return $config['endpoint'] !== '' && $config['region'] !== '' && $config['bucket'] !== '' && $config['access_key'] !== '' && $config['secret_key'] !== '';
}

function mozzy_assistance_s3_test_connection($provider)
{
    $config = mozzy_assistance_s3_config($provider);
    $response = mozzy_assistance_s3_request($provider, 'GET', '', [
        'list-type' => '2',
        'max-keys' => 1,
        'prefix' => $config['object_prefix'],
    ], ['timeout' => 30]);

    if (is_wp_error($response)) {
        return $response;
    }
    if (wp_remote_retrieve_response_code($response) !== 200) {
        return mozzy_assistance_s3_error($provider, 'verify the saved bucket connection', $response);
    }

    return true;
}

function mozzy_assistance_s3_encode_path($path)
{
    return implode('/', array_map('rawurlencode', explode('/', ltrim((string) $path, '/'))));
}

function mozzy_assistance_s3_query($query)
{
    if ($query === []) {
        return '';
    }
    ksort($query);
    $parts = [];
    foreach ($query as $key => $value) {
        $parts[] = rawurlencode((string) $key).'='.rawurlencode((string) $value);
    }

    return implode('&', $parts);
}

function mozzy_assistance_s3_request($provider, $method, $key = '', $query = [], $arguments = [])
{
    $config = mozzy_assistance_s3_config($provider);
    if (! mozzy_assistance_s3_connected($provider)) {
        return new WP_Error('mozzy_backup_s3_config', 'The '.($provider === 'backblaze_b2' ? 'Backblaze B2' : 'S3-compatible').' destination is not fully configured.');
    }
    $endpoint = wp_parse_url($config['endpoint']);
    if (! is_array($endpoint) || ($endpoint['scheme'] ?? '') !== 'https' || empty($endpoint['host']) || ! empty($endpoint['user']) || ! empty($endpoint['pass']) || ! empty($endpoint['query']) || ! empty($endpoint['fragment'])) {
        return new WP_Error('mozzy_backup_s3_endpoint', 'The object-storage endpoint must be a public HTTPS origin.');
    }

    $method = strtoupper((string) $method);
    $base_path = isset($endpoint['path']) ? rtrim($endpoint['path'], '/') : '';
    $canonical_uri = $base_path.'/'.mozzy_assistance_s3_encode_path($config['bucket'].($key !== '' ? '/'.$key : ''));
    $canonical_uri = $canonical_uri !== '' ? $canonical_uri : '/';
    $canonical_query = mozzy_assistance_s3_query($query);
    $body = isset($arguments['body']) ? (string) $arguments['body'] : '';
    $payload_hash = hash('sha256', $body);
    $timestamp = gmdate('Ymd\THis\Z');
    $date = substr($timestamp, 0, 8);
    $host = strtolower($endpoint['host']).(! empty($endpoint['port']) ? ':'.(int) $endpoint['port'] : '');
    $headers = [
        'host' => $host,
        'x-amz-content-sha256' => $payload_hash,
        'x-amz-date' => $timestamp,
    ];
    foreach ((array) ($arguments['headers'] ?? []) as $name => $value) {
        $headers[strtolower(trim((string) $name))] = trim(preg_replace('/\s+/', ' ', (string) $value));
    }
    ksort($headers);
    $canonical_headers = '';
    foreach ($headers as $name => $value) {
        $canonical_headers .= $name.':'.$value."\n";
    }
    $signed_headers = implode(';', array_keys($headers));
    $canonical_request = implode("\n", [$method, $canonical_uri, $canonical_query, $canonical_headers, $signed_headers, $payload_hash]);
    $scope = $date.'/'.$config['region'].'/s3/aws4_request';
    $string_to_sign = "AWS4-HMAC-SHA256\n".$timestamp."\n".$scope."\n".hash('sha256', $canonical_request);
    $date_key = hash_hmac('sha256', $date, 'AWS4'.$config['secret_key'], true);
    $region_key = hash_hmac('sha256', $config['region'], $date_key, true);
    $service_key = hash_hmac('sha256', 's3', $region_key, true);
    $signing_key = hash_hmac('sha256', 'aws4_request', $service_key, true);
    $signature = hash_hmac('sha256', $string_to_sign, $signing_key);
    $headers['Authorization'] = 'AWS4-HMAC-SHA256 Credential='.$config['access_key'].'/'.$scope.', SignedHeaders='.$signed_headers.', Signature='.$signature;
    unset($headers['host']);

    $url = $config['endpoint'].$canonical_uri.($canonical_query !== '' ? '?'.$canonical_query : '');
    $request = array_merge($arguments, [
        'method' => $method,
        'timeout' => isset($arguments['timeout']) ? $arguments['timeout'] : 120,
        'redirection' => 0,
        'headers' => $headers,
        'body' => $body,
    ]);

    return wp_safe_remote_request($url, $request);
}

function mozzy_assistance_s3_xml_value($xml, $tag)
{
    return preg_match('/<(?:[A-Za-z0-9_-]+:)?'.preg_quote($tag, '/').'>\s*(.*?)\s*<\/(?:[A-Za-z0-9_-]+:)?'.preg_quote($tag, '/').'>/s', (string) $xml, $matches)
        ? html_entity_decode($matches[1], ENT_QUOTES | ENT_XML1, 'UTF-8')
        : '';
}

function mozzy_assistance_s3_error($provider, $action, $response)
{
    $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
    $detail = is_wp_error($response) ? $response->get_error_message() : mozzy_assistance_s3_xml_value(wp_remote_retrieve_body($response), 'Message');
    $label = $provider === 'backblaze_b2' ? 'Backblaze B2' : 'S3-compatible storage';

    return new WP_Error('mozzy_backup_s3', $label.' could not '.$action.($code ? ' (HTTP '.$code.')' : '').($detail !== '' ? ' '.$detail : ''));
}

function mozzy_assistance_s3_remote_id($key)
{
    return rtrim(strtr(base64_encode((string) $key), '+/', '-_'), '=');
}

function mozzy_assistance_s3_remote_key($provider, $id)
{
    $padding = strlen((string) $id) % 4;
    $decoded = base64_decode(strtr((string) $id, '-_', '+/').($padding ? str_repeat('=', 4 - $padding) : ''), true);
    $config = mozzy_assistance_s3_config($provider);

    return is_string($decoded) && strpos($decoded, $config['object_prefix']) === 0 ? $decoded : false;
}

function mozzy_assistance_s3_upload($provider, $path)
{
    $config = mozzy_assistance_s3_config($provider);
    $key = $config['object_prefix'].basename($path);
    $init = mozzy_assistance_s3_request($provider, 'POST', $key, ['uploads' => '']);
    $upload_id = is_wp_error($init) ? '' : mozzy_assistance_s3_xml_value(wp_remote_retrieve_body($init), 'UploadId');
    if (is_wp_error($init) || ! in_array(wp_remote_retrieve_response_code($init), [200, 201], true) || $upload_id === '') {
        return mozzy_assistance_s3_error($provider, 'start the multipart upload', $init);
    }

    $handle = fopen($path, 'rb');
    if (! is_resource($handle)) {
        return new WP_Error('mozzy_backup_s3_read', 'The local backup could not be opened for object-storage upload.');
    }
    $parts = [];
    $part_number = 1;
    $failed = null;
    $chunk_size = max(5 * 1024 * 1024, (int) apply_filters('mozzy_assistance_s3_part_size', 8 * 1024 * 1024));
    while (! feof($handle)) {
        $chunk = fread($handle, $chunk_size);
        if (! is_string($chunk) || ($chunk === '' && ! feof($handle))) {
            $failed = new WP_Error('mozzy_backup_s3_read', 'The backup could not be read during multipart upload.');
            break;
        }
        if ($chunk === '') {
            break;
        }
        $response = mozzy_assistance_s3_request($provider, 'PUT', $key, ['partNumber' => $part_number, 'uploadId' => $upload_id], [
            'headers' => ['Content-Length' => (string) strlen($chunk)],
            'body' => $chunk,
        ]);
        $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
        $etag = is_wp_error($response) ? '' : trim((string) wp_remote_retrieve_header($response, 'etag'), '" ');
        unset($chunk);
        if (! in_array($code, [200, 201], true) || $etag === '') {
            $failed = mozzy_assistance_s3_error($provider, 'upload backup part '.$part_number, $response);
            break;
        }
        $parts[] = ['number' => $part_number, 'etag' => $etag];
        $part_number++;
    }
    fclose($handle);

    if (is_wp_error($failed)) {
        mozzy_assistance_s3_request($provider, 'DELETE', $key, ['uploadId' => $upload_id]);

        return $failed;
    }
    $completion = '<CompleteMultipartUpload>';
    foreach ($parts as $part) {
        $completion .= '<Part><PartNumber>'.(int) $part['number'].'</PartNumber><ETag>&quot;'.esc_html($part['etag']).'&quot;</ETag></Part>';
    }
    $completion .= '</CompleteMultipartUpload>';
    $response = mozzy_assistance_s3_request($provider, 'POST', $key, ['uploadId' => $upload_id], [
        'headers' => ['Content-Type' => 'application/xml'],
        'body' => $completion,
    ]);
    if (is_wp_error($response) || ! in_array(wp_remote_retrieve_response_code($response), [200, 201], true)) {
        mozzy_assistance_s3_request($provider, 'DELETE', $key, ['uploadId' => $upload_id]);

        return mozzy_assistance_s3_error($provider, 'complete the multipart upload', $response);
    }

    return ['id' => mozzy_assistance_s3_remote_id($key), 'key' => $key];
}

function mozzy_assistance_s3_list($provider, $limit = 100, $include_parts = false)
{
    $config = mozzy_assistance_s3_config($provider);
    $body = ''; $token = '';
    for ($page = 0; $page < 50; $page++) {
        $args = ['list-type' => '2', 'max-keys' => 1000, 'prefix' => $config['object_prefix']];
        if ($token !== '') { $args['continuation-token'] = $token; }
        $response = mozzy_assistance_s3_request($provider, 'GET', '', $args);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) { return mozzy_assistance_s3_error($provider, 'list remote backups', $response); }
        $part = wp_remote_retrieve_body($response); $body .= $part;
        $token = mozzy_assistance_s3_xml_value($part, 'NextContinuationToken');
        if ($token === '') {
            if (mozzy_assistance_s3_xml_value($part, 'IsTruncated') === 'true') { return new WP_Error('mozzy_set_list', 'Incomplete object-storage listing; retention was not applied.'); }
            break;
        }
    }
    if ($token !== '') { return new WP_Error('mozzy_set_list', 'The object-storage listing exceeded the supported number of pages.'); }
    preg_match_all('/<Contents>(.*?)<\/Contents>/s', $body, $matches);
    $items = [];
    foreach ($matches[1] ?? [] as $object) {
        $key = mozzy_assistance_s3_xml_value($object, 'Key');
        $name = sanitize_file_name(basename($key));
        if (strpos($key, $config['object_prefix']) !== 0 || ! mozzy_assistance_set_safe_name($name)) {
            continue;
        }
        if (! $include_parts && mozzy_assistance_set_is_part($name)) { continue; }
        $etag = trim(mozzy_assistance_s3_xml_value($object, 'ETag'), '" ');
        $items[] = [
            'id' => mozzy_assistance_s3_remote_id($key),
            'name' => $name,
            'bytes' => max(0, (int) mozzy_assistance_s3_xml_value($object, 'Size')),
            'created_at' => strtotime(mozzy_assistance_s3_xml_value($object, 'LastModified')) ?: 0,
            'sha256' => '',
            'md5' => preg_match('/^[a-f0-9]{32}$/i', $etag) ? strtolower($etag) : '',
            'encrypted' => substr($name, -4) === '.mzb',
            'key_id' => '',
        ];
    }

    return $items;
}

function mozzy_assistance_s3_cleanup($provider)
{
    $settings = mozzy_assistance_backup_settings();
    $items = mozzy_assistance_s3_list($provider, 100, true);
    if (is_wp_error($items)) {
        return;
    }
    usort($items, function ($first, $second) { return $second['created_at'] - $first['created_at']; });
    foreach (mozzy_assistance_set_expired_files($items, max(1, min(30, (int) $settings['retention']))) as $item) {
        $key = mozzy_assistance_s3_remote_key($provider, $item['id']);
        if ($key !== false) {
            mozzy_assistance_s3_request($provider, 'DELETE', $key);
        }
    }
}

function mozzy_assistance_s3_download($provider, $remote, $target_path, $offset)
{
    $key = mozzy_assistance_s3_remote_key($provider, $remote['id'] ?? '');
    if ($key === false) {
        return new WP_Error('mozzy_recovery_s3_id', 'The selected object-storage backup identifier is invalid.');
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
    $end = (int) $offset + $chunk_size - 1;
    $response = mozzy_assistance_s3_request($provider, 'GET', $key, [], [
        'headers' => ['Range' => 'bytes='.(int) $offset.'-'.$end],
        'stream' => true,
        'filename' => $chunk_path,
    ]);
    $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
    if (! in_array($code, [200, 206], true) || ! is_file($chunk_path)) {
        is_file($chunk_path) && wp_delete_file($chunk_path);

        return mozzy_assistance_s3_error($provider, 'download the next recovery chunk', $response);
    }
    $content_range = (string) wp_remote_retrieve_header($response, 'content-range');
    if ($code === 206 && (! preg_match('/bytes\s+(\d+)-(\d+)\/(\d+|\*)/i', $content_range, $matches) || (int) $matches[1] !== (int) $offset)) {
        wp_delete_file($chunk_path);

        return new WP_Error('mozzy_recovery_s3_range', 'Object storage returned an unexpected recovery byte range.');
    }
    if ($code === 200 && (int) $offset !== 0) {
        wp_delete_file($chunk_path);

        return new WP_Error('mozzy_recovery_s3_resume', 'Object storage did not honor the recovery resume offset.');
    }
    $chunk_bytes = filesize($chunk_path);
    $source = fopen($chunk_path, 'rb');
    $target = fopen($target_path, 'c+b');
    if (! is_resource($source) || ! is_resource($target) || ! ftruncate($target, (int) $offset) || fseek($target, (int) $offset) !== 0) {
        is_resource($source) && fclose($source);
        is_resource($target) && fclose($target);
        wp_delete_file($chunk_path);

        return new WP_Error('mozzy_recovery_write', 'The recovery chunk could not be checkpointed safely.');
    }
    $written = stream_copy_to_stream($source, $target);
    fflush($target);
    fclose($source);
    fclose($target);
    wp_delete_file($chunk_path);
    if ($written !== $chunk_bytes) {
        return new WP_Error('mozzy_recovery_write', 'The recovery chunk was not written completely.');
    }
    $new_offset = (int) $offset + (int) $chunk_bytes;
    $total = (int) ($remote['bytes'] ?? 0);
    if ($code === 206 && isset($matches[3]) && $matches[3] !== '*') {
        $total = (int) $matches[3];
    } elseif ($code === 200) {
        $total = $new_offset;
    }

    return ['offset' => $new_offset, 'total' => $total, 'complete' => $total > 0 && $new_offset >= $total];
}
