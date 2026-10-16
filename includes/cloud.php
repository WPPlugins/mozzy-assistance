<?php
/** Backup sources use the destination plugin's Drive authorization. No Google credentials leave WordPress. */
defined('ABSPATH') || exit;

function mozzy_assistance_cloud_api($action, $payload)
{
    // Derive the application root without introducing path traversal into HTTP URLs.
    $root = substr(MOZZY_ASSISTANCE_CONNECT_URL, 0, -strlen('/connect/wordpress'));
    $response = wp_remote_post($root.'/api/v1/wordpress/'.$action, ['timeout'=>30, 'redirection'=>0,
        'headers'=>['Accept'=>'application/json','Content-Type'=>'application/json','Authorization'=>'Bearer '.(mozzy_assistance_settings()['token'] ?? '')], 'body'=>wp_json_encode($payload)]);
    $body = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 || ! is_array($body)) throw new RuntimeException('Geckada could not complete this request. Update the Geckada app, or use a Google Drive source folder below.');
    return $body;
}

add_action('admin_init', function () {
    // Saving a page (including Elementor AJAX) must never wait for Geckada.
    if (wp_doing_ajax() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    if (! current_user_can('mozzy_access_owner') || ! mozzy_assistance_is_enabled() || get_transient('mozzy_cloud_source_reported')) return;
    if (! wp_next_scheduled('mozzy_assistance_cloud_report_source')) {
        wp_schedule_single_event(time() + 1, 'mozzy_assistance_cloud_report_source');
    }
});

function mozzy_assistance_cloud_report_source()
{
    if (! mozzy_assistance_is_enabled() || get_transient('mozzy_cloud_source_reported')) return;
    $settings = mozzy_assistance_backup_settings();
    try { mozzy_assistance_cloud_api('backup-sources', ['google_drive'=>['folder_id'=>$settings['google_folder_id'] ?: null, 'folder_name'=>$settings['google_folder_name'] ?: null]]); set_transient('mozzy_cloud_source_reported', true, HOUR_IN_SECONDS); }
    catch (Throwable $error) { set_transient('mozzy_cloud_source_reported', true, 5 * MINUTE_IN_SECONDS); }
}
add_action('mozzy_assistance_cloud_report_source', 'mozzy_assistance_cloud_report_source');

add_action('admin_post_mozzy_assistance_cloud_select', function () {
    if (! mozzy_assistance_access_allowed('owner')) wp_die('Owner administrator access is required.');
    check_admin_referer('mozzy_assistance_cloud_select');
    $root = substr(MOZZY_ASSISTANCE_CONNECT_URL, 0, -strlen('/connect/wordpress'));
    $ready = wp_remote_get($root.'/api/v1/wordpress/clone/ready', ['timeout'=>10, 'redirection'=>0, 'headers'=>['Accept'=>'application/json']]);
    $available = is_wp_error($ready) ? null : json_decode(wp_remote_retrieve_body($ready), true);
    if (! is_array($available) || empty($available['available']) || wp_remote_retrieve_response_code($ready)!==200) {
        mozzy_assistance_set_notice('error', 'Client selection needs the updated Geckada app. You can browse a Google Drive source folder directly below.');
        wp_safe_redirect(admin_url('admin.php?page=geckada-restore')); exit;
    }
    $state = mozzy_assistance_base64url(random_bytes(32)); $verifier = mozzy_assistance_base64url(random_bytes(32));
    set_transient('mozzy_cloud_authorization_'.$state, ['owner'=>get_current_user_id(), 'verifier'=>$verifier], 10 * MINUTE_IN_SECONDS);
    wp_redirect(add_query_arg(['site_url'=>rtrim(home_url('/'), '/'), 'redirect_uri'=>admin_url('admin-post.php?action=mozzy_assistance_cloud_callback'),
        'state'=>$state, 'code_challenge'=>mozzy_assistance_base64url(hash('sha256', $verifier, true))], MOZZY_ASSISTANCE_CONNECT_URL.'/clone'));
    exit;
});

add_action('admin_post_mozzy_assistance_cloud_callback', function () {
    if (! mozzy_assistance_access_allowed('owner')) wp_die('Owner administrator access is required.');
    $state = sanitize_text_field(wp_unslash($_GET['state'] ?? '')); $pending = get_transient('mozzy_cloud_authorization_'.$state);
    try {
        if (! is_array($pending) || $pending['owner'] !== get_current_user_id()) throw new RuntimeException('Client selection expired. Choose the client again.');
        delete_transient('mozzy_cloud_authorization_'.$state);
        $source = mozzy_assistance_cloud_api('clone/exchange', ['code'=>sanitize_text_field(wp_unslash($_GET['code'] ?? '')), 'code_verifier'=>$pending['verifier'], 'site_url'=>rtrim(home_url('/'), '/')]);
        if (! preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $source['folder_id'] ?? '')) throw new RuntimeException('The client did not provide a valid backup folder.');
        update_user_meta(get_current_user_id(), 'mozzy_cloud_source', array_intersect_key($source, array_flip(['source_name','source_url','folder_id','folder_name'])));
    } catch (Throwable $error) { mozzy_assistance_set_notice('error', $error->getMessage()); }
    wp_safe_redirect(admin_url('admin.php?page=geckada-restore')); exit;
});

function mozzy_assistance_cloud_folder($value)
{
    if (preg_match('~^https://drive\.google\.com/drive/(?:u/[0-9]+/)?folders/([A-Za-z0-9_-]+)(?:[?/#].*)?$~D', trim($value), $match)) $value = $match[1];
    if (! preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $value)) throw new RuntimeException('Choose a Google Drive folder ID or its folder link.');
    return $value;
}

function mozzy_assistance_cloud_json($url, $token, $query)
{
    $response = mozzy_assistance_backup_google_request('GET', add_query_arg($query, $url), $token, ['redirection'=>0]);
    $body = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 || ! is_array($body)) throw new RuntimeException('Google Drive could not read this backup source. Check that the connected account and OAuth application can access the client’s files.');
    return $body;
}

function mozzy_assistance_cloud_catalog($folder)
{
    $folder = mozzy_assistance_cloud_folder($folder); $token = mozzy_assistance_backup_access_token();
    if (is_wp_error($token)) throw new RuntimeException('Connect Google Drive on this website before browsing a backup source.');
    $meta = mozzy_assistance_cloud_json('https://www.googleapis.com/drive/v3/files/'.rawurlencode($folder), $token, ['fields'=>'id,name,mimeType,trashed', 'supportsAllDrives'=>'true']);
    if (($meta['mimeType'] ?? '') !== 'application/vnd.google-apps.folder' || ! empty($meta['trashed'])) throw new RuntimeException('Select an available Google Drive folder.');
    $files = []; $page = '';
    for ($i=0; $i<20; $i++) {
        $body = mozzy_assistance_cloud_json('https://www.googleapis.com/drive/v3/files', $token, array_filter([
            'q'=>"'".$folder."' in parents and trashed = false", 'pageSize'=>1000, 'pageToken'=>$page,
            'fields'=>'nextPageToken,incompleteSearch,files(id,name,size,md5Checksum,version,modifiedTime,mimeType,capabilities(canDownload))',
            'supportsAllDrives'=>'true', 'includeItemsFromAllDrives'=>'true']));
        if (! empty($body['incompleteSearch'])) throw new RuntimeException('Google Drive returned an incomplete scan. Try a dedicated client backup folder.');
        foreach ($body['files'] ?? [] as $file) {
            if (preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $file['id'] ?? '') && ($file['capabilities']['canDownload'] ?? false) && ($file['size'] ?? 0)>0
                && preg_match('/^[a-f0-9]{32}$/D', $file['md5Checksum'] ?? '') && isset($file['version'], $file['modifiedTime'])) $files[]=$file;
        }
        $page=$body['nextPageToken'] ?? ''; if ($page==='') break;
    }
    if ($page!=='') throw new RuntimeException('The folder is too large to scan completely. Use a dedicated client backup folder.');
    return mozzy_assistance_cloud_group_sets($files,$folder,$meta['name'],'google_drive');
}

function mozzy_assistance_cloud_group_sets($files,$folder,$name,$provider)
{
    $sets=[];
    foreach ($files as $master) {
        if (! preg_match('/^(.*)-wp-manifest-(.+)-(mozzy|geckada)-backup-([A-Za-z0-9]{20})\.(zip|mzb)$/D', $master['name'], $match)) continue;
        $pattern='/^'.preg_quote($match[1], '/').'-wp-(?:database|core|plugins|themes|uploads|other)-'.preg_quote($match[2], '/').'-'.$match[3].'-backup-'.$match[4].'(?:-part-[0-9]+)?\.'.$match[5].'$/D';
        $parts=array_values(array_filter($files, function ($file) use ($pattern) { return preg_match($pattern, $file['name']); })); $selected=array_merge([$master],$parts);
        if (!$parts || count(array_unique(array_column($selected,'name')))!==count($selected) || count(array_filter($files,function($file)use($master){return $file['name']===$master['name'];}))!==1) continue;
        $sets[]=['id'=>$master['id'],'source'=>str_replace('-', ' ', $match[1]),'label'=>str_replace('UTC',' UTC',$match[2]),'parts'=>count($parts),'bytes'=>array_sum(array_column($selected,'size')),'encrypted'=>$match[5]==='mzb','files'=>$selected];
    }
    usort($sets,function($a,$b){return strcmp($b['files'][0]['modifiedTime'],$a['files'][0]['modifiedTime']);});
    set_transient('mozzy_cloud_catalog_'.get_current_user_id(), ['folder'=>$folder,'name'=>$name,'sets'=>$sets,'provider'=>$provider], 15 * MINUTE_IN_SECONDS);
    return ['folder'=>$folder,'name'=>$name,'backups'=>array_map(function($set){unset($set['files']);$set['size']=size_format($set['bytes'],1);return $set;},$sets)];
}

function mozzy_assistance_cloud_create($backup, $key='')
{
    $catalog=get_transient('mozzy_cloud_catalog_'.get_current_user_id()); $set=null;
    foreach ($catalog['sets'] ?? [] as $candidate) if ($candidate['id']===$backup) $set=$candidate;
    if (!$set) throw new RuntimeException('The backup selection expired. Scan its source folder again.');
    if ($set['encrypted'] && $key==='') throw new RuntimeException('Select this backup’s recovery key before importing it.');
    $free=disk_free_space(mozzy_assistance_backup_directory());
    if ($free!==false && $free < 2 * $set['bytes'] + 20 * 1024 * 1024) throw new RuntimeException('The host needs more free disk space to fetch and verify this backup.');
    $state=mozzy_assistance_import_create('migrate',$key);
    $state['cloud_provider']=$catalog['provider'] ?? 'google_drive';
    $state['phase']='cloud'; $state['cloud_files']=$set['files']; $state['cloud_folder']=$catalog['folder']; $state['cloud_label']=$set['label']; $state['cloud_index']=0;
    $state['cloud_total']=$set['bytes']; mozzy_assistance_import_save($state); return $state;
}

// A failed dual-stack connection gets an IPv4-only retry without weakening TLS.
add_action('http_api_curl',function($handle,$args,$url){
    if (!empty($args['geckada_ipv4_retry']) && (strpos($url,'https://www.googleapis.com/drive/v3/files/')===0 || strpos($url,'https://content.googleapis.com/drive/v3/files/')===0) && defined('CURL_IPRESOLVE_V4')) {
        curl_setopt($handle,CURLOPT_IPRESOLVE,CURL_IPRESOLVE_V4);
        curl_setopt($handle,CURLOPT_FRESH_CONNECT,true);
    }
},10,3);

/** Keep individual requests bounded; adapt to the observed source throughput. */
function mozzy_assistance_cloud_range_bytes($state)
{
    return max(2*1024*1024, min(32*1024*1024, (int)($state['cloud_range_bytes'] ?? 8*1024*1024)));
}
function mozzy_assistance_cloud_transfer_timing(&$state, $bytes, $seconds)
{
    $seconds=max(0.001,$seconds);
    $rate=$bytes/$seconds;
    $state['cloud_bytes_per_second']=(int)(empty($state['cloud_bytes_per_second'])?$rate:0.7*$state['cloud_bytes_per_second']+0.3*$rate);
    // Aim for four seconds of source I/O, with hard memory-independent bounds.
    if($bytes>=2*1024*1024)$state['cloud_range_bytes']=max(2*1024*1024,min(32*1024*1024,(int)(min($rate,$state['cloud_bytes_per_second'])*4)));
}
function mozzy_assistance_cloud_validate_file($file, $folder, $token)
{
    $meta=mozzy_assistance_cloud_json('https://www.googleapis.com/drive/v3/files/'.rawurlencode($file['id']),$token,['fields'=>'id,name,size,md5Checksum,version,trashed,parents','supportsAllDrives'=>'true']);
    if (!empty($meta['trashed']) || !in_array($folder,$meta['parents'] ?? [],true)) throw new RuntimeException('A backup file is no longer in the selected source folder. Select the backup again.');
    foreach (['name','size','md5Checksum','version'] as $field) if ((string)($meta[$field] ?? '')!==(string)$file[$field]) throw new RuntimeException('The backup changed during transfer. Discard the import and select it again.');
}
function mozzy_assistance_cloud_step(&$state)
{
    if (($state['cloud_provider'] ?? 'google_drive') !== 'google_drive') { mozzy_assistance_restore_object_step($state); return; }
    $index=$state['cloud_index'];
    if ($index>=count($state['cloud_files'])) { $state['phase']='extract'; mozzy_assistance_import_save($state); return; }
    $file=$state['cloud_files'][$index]; $token=mozzy_assistance_backup_access_token();
    if (is_wp_error($token)) throw new RuntimeException('Google Drive authorization expired. Reconnect Drive, then reload to resume.');
    $host=(int)($state['cloud_failures'] ?? 0)>=2?'content.googleapis.com':'www.googleapis.com';
    $url='https://'.$host.'/drive/v3/files/'.rawurlencode($file['id']);
    $key=hash('sha256',$file['name']); $offset=(int)($state['files'][$key]['offset'] ?? 0); $total=(int)$file['size'];
    // One metadata check at either end, rather than another round trip for every range.
    if ($offset===0) mozzy_assistance_cloud_validate_file($file,$state['cloud_folder'],$token);
    if ($offset<$total) {
        $end=min($total-1,$offset+mozzy_assistance_cloud_range_bytes($state)-1); $temporary=mozzy_assistance_import_directory($state['id']).'/cloud-chunk';
        $started=microtime(true); $range_bytes=$end-$offset+1;
        $timeout=max(20,min(60,(int)ceil($range_bytes/max(128*1024,(int)($state['cloud_bytes_per_second'] ?? 1024*1024))*2+10)));
        $response=wp_remote_get(add_query_arg(['alt'=>'media','supportsAllDrives'=>'true'],$url), ['httpversion'=>'1.1','geckada_ipv4_retry'=>!empty($state['cloud_failures']),'timeout'=>$timeout,'redirection'=>0,'stream'=>true,'filename'=>$temporary,
            'limit_response_size'=>$end-$offset+1,'headers'=>['Authorization'=>'Bearer '.$token,'Range'=>'bytes='.$offset.'-'.$end,'Accept-Encoding'=>'identity']]);
        try {
            clearstatcache(true,$temporary);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==206 || wp_remote_retrieve_header($response,'content-range')!=='bytes '.$offset.'-'.$end.'/'.$total
                || !is_file($temporary) || filesize($temporary)!==$end-$offset+1) {
                $state['cloud_range_bytes']=max(2*1024*1024,(int)(mozzy_assistance_cloud_range_bytes($state)/2));
                $state['cloud_failures']=(int)($state['cloud_failures'] ?? 0)+1;
                if(is_wp_error($response) && $state['cloud_failures']<3 && !empty($state['automatic_restore'])) return;
                $reason=is_wp_error($response)?$response->get_error_message():'HTTP '.wp_remote_retrieve_response_code($response).', '.(is_file($temporary)?filesize($temporary):0).' of '.$range_bytes.' bytes';
                throw new RuntimeException('Google Drive returned an incomplete download for '.sanitize_text_field($file['name']).' ('.sanitize_text_field($reason).'). Confirmed chunks are saved. Resume to retry, or check this file in Drive if it keeps failing.');
            }
            $state['cloud_failures']=0;
            $offset=mozzy_assistance_import_chunk($state,$file['name'],$total,$offset,$temporary);
            mozzy_assistance_cloud_transfer_timing($state,$range_bytes,microtime(true)-$started);
        } finally { if(is_file($temporary)) wp_delete_file($temporary); mozzy_assistance_import_save($state); }
    }
    if ($offset===$total) {
        mozzy_assistance_cloud_validate_file($file,$state['cloud_folder'],$token);
        if (!hash_equals($file['md5Checksum'],hash_file('md5',$state['files'][$key]['path']))) throw new RuntimeException('A downloaded file failed its Google Drive checksum. Discard and select the backup again.');
        $state['cloud_index']++; mozzy_assistance_import_save($state);
    }
}

function mozzy_assistance_cloud_drive_setup_render($page='restore', $flat=false)
{
    $settings=mozzy_assistance_backup_settings();
    $configured=$settings['google_client_id']!=='' && mozzy_assistance_backup_decrypt($settings['google_client_secret'])!=='';
    ?>
    <?php if ($flat) { ?><div id="geckada-drive-setup"><h3 tabindex="-1" data-drive-manual-heading>Manual connection</h3><?php } else { ?>
    <details class="mozzy-import-accordion" <?php echo $configured ? '' : 'open'; ?> id="geckada-drive-setup">
        <summary><span>Google Drive connection</span><small>Your Google application</small></summary>
    <?php } ?>
        <div class="mozzy-import-accordion-content">
            <p>Connect directly from WordPress. Use the same Google OAuth application and account that created the client backups, so its file-only access can read them.</p>
            <p>Add this authorized redirect URI to your Google OAuth web application:</p><code><?php echo esc_html(admin_url('admin-post.php?action=geckada_google_callback')); ?></code>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_cloud_google_settings"><input type="hidden" name="return_page" value="<?php echo esc_attr($page); ?>"><?php wp_nonce_field('mozzy_assistance_cloud_google_settings'); ?>
                <label class="mozzy-assistance-field"><span>Google OAuth client ID</span><input type="text" name="google_client_id" value="<?php echo esc_attr($settings['google_client_id']); ?>" autocomplete="off" required></label>
                <label class="mozzy-assistance-field"><span>Google OAuth client secret</span><input type="password" name="google_client_secret" autocomplete="new-password" placeholder="<?php echo $configured ? 'Saved · leave blank to keep' : ''; ?>"></label>
                <?php if ($page==='backups') { ?><label class="mozzy-assistance-field"><span>Save future backups to this Drive folder (optional link or ID)</span><input type="text" name="google_folder_id" value="<?php echo esc_attr($settings['google_folder_id']); ?>" autocomplete="off"></label><p>Leave blank to use the Geckada Backups folder. Restore sources are selected separately.</p><?php } ?>
                <?php if ($flat) { ?><div class="mozzy-drive-form-actions"><button class="button button-secondary mozzy-action-neutral mozzy-drive-back" type="button" data-drive-manual-back>← Back</button><?php } ?>
                <button type="submit" class="button button-secondary<?php echo $flat ? ' mozzy-action-neutral' : ''; ?>">Save Google application</button>
                <?php if ($flat) { ?></div><?php } ?>
            </form>
            <?php if ($configured) { ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="mozzy_assistance_google_connect"><input type="hidden" name="return_page" value="<?php echo esc_attr($page); ?>"><?php wp_nonce_field('mozzy_assistance_google_connect'); ?><button type="submit" class="button button-primary">Connect Google Drive</button></form><?php } ?>
        </div>
    <?php if ($flat) { ?></div><?php } else { ?></details><?php } ?>
    <?php
}

add_action('admin_post_mozzy_assistance_cloud_google_settings', function () {
    if (! mozzy_assistance_access_allowed('owner')) wp_die('Owner administrator access is required.');
    check_admin_referer('mozzy_assistance_cloud_google_settings');
    $page=($_POST['return_page'] ?? '')==='restore'?'restore':'backups';
    try {
        $settings=mozzy_assistance_backup_settings(); $id=trim(sanitize_text_field(wp_unslash($_POST['google_client_id'] ?? '')));
        $secret=trim(wp_unslash($_POST['google_client_secret'] ?? ''));
        if ($id==='' || ($secret==='' && ($id!==$settings['google_client_id'] || mozzy_assistance_backup_decrypt($settings['google_client_secret'])===''))) throw new RuntimeException('Enter the Google client ID and its matching secret.');
        $values=['google_client_id'=>$id];
        if ($secret!=='') { $encrypted=mozzy_assistance_backup_encrypt($secret); if (is_wp_error($encrypted)) throw new RuntimeException($encrypted->get_error_message()); $values['google_client_secret']=$encrypted; }
        if ($id!==$settings['google_client_id']) $values+=['google_managed_grant'=>'','google_refresh_token'=>'','google_access_token'=>'','google_token_expires'=>0];
        if ($page==='backups' && isset($_POST['google_folder_id'])) { $folder=trim(wp_unslash($_POST['google_folder_id'])); $values['google_folder_id']=$folder!=='' ? mozzy_assistance_cloud_folder($folder) : ''; }
        mozzy_assistance_backup_update_settings($values); mozzy_assistance_set_notice('success','Google application saved. Connect Google Drive to authorize this website.');
    } catch (Throwable $error) { mozzy_assistance_set_notice('error',$error->getMessage()); }
    wp_safe_redirect(admin_url('admin.php?page=geckada-'.$page.'#geckada-drive-setup')); exit;
});
