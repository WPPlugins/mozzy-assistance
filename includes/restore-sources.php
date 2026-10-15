<?php
/** Recovery authorization is independent of a Geckada site activation. */
defined('ABSPATH') || exit;

function mozzy_assistance_restore_provider($provider)
{
    if (!in_array($provider,['google_drive','backblaze_b2','s3_compatible'],true)) throw new RuntimeException('Choose a supported backup source.');
    return $provider;
}
function mozzy_assistance_restore_source_keys($provider)
{
    $prefix=$provider==='google_drive'?'google_':($provider==='backblaze_b2'?'b2_':'s3_');
    return $prefix;
}
function mozzy_assistance_restore_source_save($provider,$values)
{
    $sources=(array)get_option('mozzy_assistance_restore_sources',[]);$prefix=mozzy_assistance_restore_source_keys($provider);
    $sources[$provider]=array_merge($sources[$provider]??[],array_filter($values,function($key)use($prefix){return strpos($key,$prefix)===0;},ARRAY_FILTER_USE_KEY));
    update_option('mozzy_assistance_restore_sources',$sources,false);
}
function mozzy_assistance_restore_source_with($provider,$callback,$prefix=null)
{
    mozzy_assistance_restore_provider($provider);
    $old=$GLOBALS['mozzy_restore_provider']??null;$old_prefix=$GLOBALS['mozzy_restore_prefix']??null;
    $GLOBALS['mozzy_restore_provider']=$provider;$GLOBALS['mozzy_restore_prefix']=$prefix;
    try{return $callback();}finally{$GLOBALS['mozzy_restore_provider']=$old;$GLOBALS['mozzy_restore_prefix']=$old_prefix;}
}
function mozzy_assistance_restore_source_info($provider)
{
    return mozzy_assistance_restore_source_with($provider,function()use($provider){
        $s=mozzy_assistance_backup_settings();$prefix=mozzy_assistance_restore_source_keys($provider);
        $connected=$provider==='google_drive'?(mozzy_assistance_google_connected() && (int)($s['google_recovery_expires']??0)>time()):mozzy_assistance_s3_connected($provider);
        $result=['provider'=>$provider,'connected'=>$connected,'folder'=>$provider==='google_drive'?$s['google_folder_id']:trim($s[$prefix.'path'],'/'), 'fields'=>[]];
        if($provider==='google_drive') {
            $result['configured']=true;
            $result['connection_version']=hash('sha256',$s['google_managed_grant']);
            // JSON is consumed by window.open, so use URL separators rather than HTML entities.
            $result['connect_url']=html_entity_decode(wp_nonce_url(admin_url('admin-post.php?action=mozzy_assistance_google_managed_connect&return_page=restore&popup=1'),'mozzy_assistance_google_managed_connect'),ENT_QUOTES,'UTF-8');
        }else foreach(['endpoint','region','bucket','path','access_key']as$key)$result['fields'][$key]=$s[$prefix.$key];
        return $result;
    });
}
function mozzy_assistance_restore_source_settings($provider,$input)
{
    return mozzy_assistance_restore_source_with($provider,function()use($provider,$input){
        $old=mozzy_assistance_backup_settings();$prefix=mozzy_assistance_restore_source_keys($provider);$values=[];
        if($provider==='google_drive') {
            throw new RuntimeException('Use Connect to sign in with Google through Geckada.');
        } else {
            $endpoint=trim($input['endpoint']??'');$parts=wp_parse_url($endpoint);
            if(($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||!in_array($parts['path']??'',['','/'],true))throw new RuntimeException('Use a public HTTPS storage endpoint without credentials or a path.');
            foreach(['endpoint','region','bucket','path','access_key']as$key)$values[$prefix.$key]=trim(sanitize_text_field($input[$key]??''));
            if($values[$prefix.'region']===''||$values[$prefix.'bucket']===''||$values[$prefix.'access_key']==='')throw new RuntimeException('Enter the region, bucket and access key.');
            $secret=$input['secret']??'';$values[$prefix.'secret_key']=$secret!==''?mozzy_assistance_backup_encrypt($secret):$old[$prefix.'secret_key'];
            if(mozzy_assistance_backup_decrypt($values[$prefix.'secret_key'])==='')throw new RuntimeException('Enter the storage secret key.');
        }
        foreach($values as$value)if(is_wp_error($value))throw new RuntimeException($value->get_error_message());
        $previous=(array)get_option('mozzy_assistance_restore_sources',[]);
        mozzy_assistance_restore_source_save($provider,$values);
        try { if($provider!=='google_drive'){$test=mozzy_assistance_s3_test_connection($provider);if(is_wp_error($test))throw new RuntimeException($test->get_error_message());} }
        catch(Throwable $error){update_option('mozzy_assistance_restore_sources',$previous,false);throw $error;}
        return mozzy_assistance_restore_source_info($provider);
    });
}
function mozzy_assistance_restore_source_folders($provider,$prefix='')
{
    return mozzy_assistance_restore_source_with($provider,function()use($provider,$prefix){
        if($provider==='google_drive'){
            $token=mozzy_assistance_backup_access_token();if(is_wp_error($token))throw new RuntimeException('Connect Google Drive to browse your backups.');
            $parent=$prefix!==''?(string)$prefix:'root';
            if(!preg_match('/^[A-Za-z0-9_-]{1,200}$/D',$parent))throw new RuntimeException('Use a valid Google Drive folder.');
            $folders=[];$page='';
            for($i=0;$i<20;$i++){
                $query=['q'=>"mimeType = 'application/vnd.google-apps.folder' and trashed = false and '".$parent."' in parents",'pageSize'=>1000,'fields'=>'files(id,name),nextPageToken','orderBy'=>'name','supportsAllDrives'=>'true','includeItemsFromAllDrives'=>'true'];
                if($page!=='')$query['pageToken']=$page;
                $body=mozzy_assistance_cloud_json('https://www.googleapis.com/drive/v3/files',$token,$query);
                foreach($body['files']??[]as$folder)$folders[]=['id'=>$folder['id'],'name'=>$folder['name']];
                $page=$body['nextPageToken']??'';if($page==='')break;
            }
            if($page!=='')throw new RuntimeException('Choose a more specific folder using the folder link below.');
            return ['folders'=>$folders,'current'=>$parent];
        }
        $prefix=mozzy_assistance_restore_object_prefix($prefix);
        $response=mozzy_assistance_s3_request($provider,'GET','',['list-type'=>'2','max-keys'=>1000,'prefix'=>$prefix,'delimiter'=>'/']);
        if(is_wp_error($response)||wp_remote_retrieve_response_code($response)!==200)throw new RuntimeException('Storage could not list this folder. Check the source connection.');
        $xml=wp_remote_retrieve_body($response);if(mozzy_assistance_s3_xml_value($xml,'IsTruncated')==='true')throw new RuntimeException('There are too many folders to display. Enter a more specific folder path.');
        preg_match_all('/<CommonPrefixes>(.*?)<\/CommonPrefixes>/s',$xml,$matches);$folders=[];
        foreach($matches[1]??[]as$match){$key=mozzy_assistance_s3_xml_value($match,'Prefix');$folders[]=['id'=>$key,'name'=>basename(rtrim($key,'/'))];}
        return ['folders'=>$folders,'current'=>$prefix];
    },$prefix);
}
function mozzy_assistance_restore_object_prefix($prefix)
{
    $prefix=trim((string)$prefix,'/');
    if(strlen($prefix)>1000||strpos($prefix,'\\')!==false||preg_match('/[\x00-\x1f]/',$prefix))throw new RuntimeException('Use a valid storage folder path.');
    foreach(explode('/',$prefix)as$segment)if(in_array($segment,['.','..'],true))throw new RuntimeException('Use a valid storage folder path.');
    return $prefix===''?'':$prefix.'/';
}
function mozzy_assistance_restore_object_catalog($provider,$folder)
{
    $folder=mozzy_assistance_restore_object_prefix($folder);
    return mozzy_assistance_restore_source_with($provider,function()use($provider,$folder){
        $files=[];$token='';
        for($i=0;$i<20;$i++){
            $query=['list-type'=>'2','max-keys'=>1000,'prefix'=>$folder];if($token!=='')$query['continuation-token']=$token;
            $response=mozzy_assistance_s3_request($provider,'GET','',$query);
            if(is_wp_error($response)||wp_remote_retrieve_response_code($response)!==200)throw new RuntimeException('Storage could not scan this backup folder.');
            $xml=wp_remote_retrieve_body($response);preg_match_all('/<Contents>(.*?)<\/Contents>/s',$xml,$matches);
            foreach($matches[1]??[]as$object){$key=mozzy_assistance_s3_xml_value($object,'Key');$name=basename($key);$size=(int)mozzy_assistance_s3_xml_value($object,'Size');$etag=trim(mozzy_assistance_s3_xml_value($object,'ETag'),'" ');
                if(strpos($key,$folder)!==0||!mozzy_assistance_set_safe_name($name)||$size<1)continue;
                $files[]=['id'=>mozzy_assistance_s3_remote_id($key),'name'=>$name,'size'=>$size,'version'=>$etag,'md5Checksum'=>preg_match('/^[a-f0-9]{32}$/i',$etag)?strtolower($etag):'','modifiedTime'=>mozzy_assistance_s3_xml_value($object,'LastModified')];
            }
            $token=mozzy_assistance_s3_xml_value($xml,'NextContinuationToken');if($token===''){if(mozzy_assistance_s3_xml_value($xml,'IsTruncated')==='true')throw new RuntimeException('The backup scan was incomplete.');break;}
        }
        if($token!=='')throw new RuntimeException('Choose a more specific backup folder.');
        return mozzy_assistance_cloud_group_sets($files,$folder,$folder?:'Bucket root',$provider);
    },$folder);
}
function mozzy_assistance_restore_object_step(&$state)
{
    $provider=$state['cloud_provider'];$index=$state['cloud_index'];
    if($index>=count($state['cloud_files'])){$state['phase']='extract';mozzy_assistance_import_save($state);return;}
    $file=$state['cloud_files'][$index];
    mozzy_assistance_restore_source_with($provider,function()use(&$state,$provider,$file){
        $key=mozzy_assistance_s3_remote_key($provider,$file['id']);if($key===false)throw new RuntimeException('The backup is outside its approved source folder.');
        $hash=hash('sha256',$file['name']);$offset=(int)($state['files'][$hash]['offset']??0);$total=(int)$file['size'];
        if($offset===0){
            $meta=mozzy_assistance_s3_request($provider,'HEAD',$key);
            if(is_wp_error($meta))throw new RuntimeException('Storage could not verify the backup. Resume to retry.');
            $etag=trim((string)wp_remote_retrieve_header($meta,'etag'),'" ');
            if(wp_remote_retrieve_response_code($meta)!==200||$etag!==$file['version']||(int)wp_remote_retrieve_header($meta,'content-length')!==$total)throw new RuntimeException('The backup changed during transfer. Choose it again.');
        }
        if($offset<$total){$end=min($total-1,$offset+mozzy_assistance_cloud_range_bytes($state)-1);$tmp=mozzy_assistance_import_directory($state['id']).'/cloud-chunk';
            $started=microtime(true);$range_bytes=$end-$offset+1;
            $response=mozzy_assistance_s3_request($provider,'GET',$key,[],['timeout'=>60,'stream'=>true,'filename'=>$tmp,'limit_response_size'=>$end-$offset+1,'headers'=>['Range'=>'bytes='.$offset.'-'.$end,'If-Match'=>'"'.$file['version'].'"']]);
            try{if(is_wp_error($response)||wp_remote_retrieve_response_code($response)!==206||wp_remote_retrieve_header($response,'content-range')!=='bytes '.$offset.'-'.$end.'/'.$total||!is_file($tmp)||filesize($tmp)!==$end-$offset+1)throw new RuntimeException('The download was interrupted. Reload to resume.');$offset=mozzy_assistance_import_chunk($state,$file['name'],$total,$offset,$tmp);mozzy_assistance_cloud_transfer_timing($state,$range_bytes,microtime(true)-$started);}
            finally{if(is_file($tmp))wp_delete_file($tmp);mozzy_assistance_import_save($state);}
        }
        if($offset===$total){if($file['md5Checksum']!==''&&!hash_equals($file['md5Checksum'],hash_file('md5',$state['files'][$hash]['path'])))throw new RuntimeException('The downloaded backup failed its checksum.');$state['cloud_index']++;mozzy_assistance_import_save($state);}
    },$state['cloud_folder']);
}
function mozzy_assistance_restore_popup_complete($error='')
{
    nocache_headers();header('Content-Type: text/html; charset=utf-8');
    $origin=wp_parse_url(admin_url('/'));$origin=$origin['scheme'].'://'.$origin['host'].(isset($origin['port'])?':'.$origin['port']:'');
    $message=$error!==''?$error:'Google Drive connected. Return to Restore & Migrate.';
    $event=['type'=>$error!==''?'geckada-provider-error':'geckada-provider-connected','message'=>$message];
    echo '<!doctype html><html><head><title>Google Drive connection</title></head><body><p>'.esc_html($message).'</p><script>if(window.opener){window.opener.postMessage('.wp_json_encode($event).','.wp_json_encode($origin).');}window.close();</script></body></html>';exit;
}
