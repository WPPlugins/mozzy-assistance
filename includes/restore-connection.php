<?php
/** Recovery never needs a hosted activation. Connector credentials remain dormant until verification. */
defined('ABSPATH') || exit;

function mozzy_assistance_restore_site_identity($url)
{
    $parts = wp_parse_url((string) $url);
    if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http','https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return '';
    return strtolower($parts['scheme'].'://'.$parts['host']).':'.($parts['port'] ?? ($parts['scheme']==='https'?443:80)).rtrim($parts['path'] ?? '', '/');
}

function mozzy_assistance_restore_connection_blocked()
{
    $pending=(array)get_option('mozzy_assistance_restore_request', []);
    return (bool)mozzy_assistance_restore_job() || in_array($pending['state']??'', ['awaiting_prebackup','restoring'], true) || is_file(mozzy_assistance_restore_directory().'/.restore-site.lock');
}

function mozzy_assistance_restore_pause_connection(&$request)
{
    $request['connector_before']=(array)get_option('mozzy_assistance_settings', []);
    $request['target_url']=rtrim(home_url('/'), '/');
    $settings=$request['connector_before'];$settings['enabled']='no';
    update_option('mozzy_assistance_settings', $settings, false);
    delete_option('mozzy_assistance_connection_check');
}

/** Capture source credentials privately before destination options are restored; never enable them here. */
function mozzy_assistance_restore_capture_connection(&$job, $table)
{
    if (!empty($job['source_connection_captured'])) return;
    $source=$job['migration']['source_url']??($job['source_site_url']??($job['set_manifest']['site_url']??''));
    $target=$job['target_url']??home_url('/');
    if (mozzy_assistance_restore_site_identity($source)==='' || mozzy_assistance_restore_site_identity($source)!==mozzy_assistance_restore_site_identity($target)) return;
    if (!preg_match('/^[A-Za-z0-9_]+$/D', $table)) throw new RuntimeException('Invalid restored options table.');
    global $wpdb;
    $raw=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM `'.$table.'` WHERE option_name=%s LIMIT 1', 'mozzy_assistance_settings'));
    $settings=is_string($raw)&&strlen($raw)<65536 ? @unserialize($raw, ['allowed_classes'=>false]) : null;
    if (is_array($settings) && is_string($settings['token']??null) && preg_match('/^mz_live_[A-Za-z0-9]{48}$/D', $settings['token'])) {
        $encrypted=mozzy_assistance_backup_encrypt($settings['token']);
        if (is_wp_error($encrypted)) throw new RuntimeException('Restored connection credentials could not be protected.');
        $job['source_connection']=['token'=>$encrypted,'enabled'=>($settings['enabled']??'no')==='yes'?'yes':'no','connection_id'=>(int)($settings['connection_id']??0)];
    }
    $job['source_connection_captured']=true;
    mozzy_assistance_restore_job_save($job);
}

function mozzy_assistance_restore_reconnect($job)
{
    if (empty($job['health_verified'])) throw new RuntimeException('Verify the restored website before reconnecting Geckada.');
    $target=$job['target_url']??home_url('/');
    if (mozzy_assistance_restore_site_identity($target)==='' || mozzy_assistance_restore_site_identity($target)!==mozzy_assistance_restore_site_identity(home_url('/'))) throw new RuntimeException('The verified restoration destination changed.');
    $candidates=[];
    if (!empty($job['connector_before']['token'])) $candidates[]=$job['connector_before'];
    if (!empty($job['source_connection']['token'])) {
        $source=$job['migration']['source_url']??($job['source_site_url']??($job['set_manifest']['site_url']??''));
        if (mozzy_assistance_restore_site_identity($source)===mozzy_assistance_restore_site_identity($target)) {
            $candidate=$job['source_connection'];$candidate['token']=mozzy_assistance_backup_decrypt($candidate['token']);$candidates[]=$candidate;
        }
    }
    $seen=[];
    foreach ($candidates as $candidate) {
        $token=$candidate['token']??'';
        if (!is_string($token)||!preg_match('/^mz_live_[A-Za-z0-9]{48}$/D', $token)||isset($seen[$token])) continue;
        $seen[$token]=true;
        // This existing endpoint validates the bearer, active project and exact destination without creating an activation.
        $response=wp_remote_post(preg_replace('~/assistance/events$~', '/wordpress/license', MOZZY_ASSISTANCE_ENDPOINT), [
            'timeout'=>10, 'redirection'=>0, 'limit_response_size'=>65536,
            'headers'=>['Authorization'=>'Bearer '.$token,'Accept'=>'application/json','Content-Type'=>'application/json'],
            'body'=>wp_json_encode(['site_url'=>home_url('/')]),
        ]);
        if (is_wp_error($response)||wp_remote_retrieve_response_code($response)!==200) continue;
        $payload=json_decode(wp_remote_retrieve_body($response), true);$license=$payload['license']??[];
        if (!is_array($license)||!is_string($license['id']??null)||$license['id']===''||($license['status']??'')!=='active'||mozzy_assistance_restore_site_identity($license['site_url']??'')!==mozzy_assistance_restore_site_identity($target)) continue;
        $enabled=($candidate['enabled']??'no')==='yes'?'yes':'no';
        mozzy_assistance_update_settings(['token'=>$token,'enabled'=>$enabled,'connection_id'=>(int)($candidate['connection_id']??0)]);
        mozzy_assistance_license_apply($payload);
        return ['state'=>$enabled==='yes'?'reconnected':'paused','message'=>$enabled==='yes'?'Restoration verified. The existing Geckada activation has been reconnected.':'Restoration verified. The existing Geckada activation is valid; monitoring remains paused.'];
    }
    // Recovery success does not depend on Geckada being reachable or a token still being valid.
    return ['state'=>'needs_connection','message'=>'Restoration verified. Geckada is disconnected or unavailable; reconnect from Overview using the existing project.'];
}

/** Keep the worker and recovery screen bootable if a restored plugin/theme fails. */
function mozzy_assistance_restore_install_guard()
{
    $directory=mozzy_assistance_restore_directory();
    $theme_root=$directory.'/.restore-recovery-theme';
    $mu=defined('WPMU_PLUGIN_DIR')?WPMU_PLUGIN_DIR:WP_CONTENT_DIR.'/mu-plugins';
    if(!wp_mkdir_p($mu)||!wp_mkdir_p($theme_root.'/geckada-recovery'))throw new RuntimeException('Cannot prepare the restore recovery guard.');
    $guard=$mu.'/geckada-restore-guard.php';
    if(is_link($guard)||(is_file($guard)&&strpos((string)file_get_contents($guard),'Geckada restore worker isolation')===false))throw new RuntimeException('The restore guard path is already occupied.');
    $control=['plugin'=>plugin_basename(MOZZY_ASSISTANCE_FILE),'theme_root'=>$theme_root];
    $code=str_replace("'{{GECKADA_RESTORE_CONTROL}}'",var_export($directory.'/.restore-control.json',true),file_get_contents(__DIR__.'/restore-guard.php'));
    foreach ([$theme_root.'/geckada-recovery/style.css'=>"/*\nTheme Name: Geckada Recovery\nVersion: 1.0\n*/\n",$theme_root.'/geckada-recovery/index.php'=>"<?php // Temporary restore worker theme.\n",$directory.'/.restore-control.json'=>wp_json_encode($control),$guard=>$code] as $path=>$contents) {
        if(is_link($path)||file_put_contents($path.'.tmp',$contents,LOCK_EX)===false||!rename($path.'.tmp',$path))throw new RuntimeException('The restore recovery guard could not be saved.');
        @chmod($path,$path===$guard?0644:0600);
    }
}
function mozzy_assistance_restore_remove_guard()
{
    $directory=mozzy_assistance_restore_directory();
    // Removing control makes any stale guard inert; only delete our own marked file.
    wp_delete_file($directory.'/.restore-control.json');
    $guard=(defined('WPMU_PLUGIN_DIR')?WPMU_PLUGIN_DIR:WP_CONTENT_DIR.'/mu-plugins').'/geckada-restore-guard.php';
    if(is_file($guard)&&!is_link($guard)&&strpos((string)file_get_contents($guard),'Geckada restore worker isolation')!==false)wp_delete_file($guard);
    foreach(['style.css','index.php']as$file)wp_delete_file($directory.'/.restore-recovery-theme/geckada-recovery/'.$file);
    @rmdir($directory.'/.restore-recovery-theme/geckada-recovery');@rmdir($directory.'/.restore-recovery-theme');
}

function mozzy_assistance_restore_capture_access(&$job, $table)
{
    if (array_key_exists('source_access',$job)) return;
    if (!preg_match('/^[A-Za-z0-9_]+$/D',$table)) throw new RuntimeException('Invalid restored options table.');
    global $wpdb;
    $raw=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM `'.$table.'` WHERE option_name=%s LIMIT 1','mozzy_assistance_access'));
    $access=is_string($raw)&&strlen($raw)<65536?@unserialize($raw,['allowed_classes'=>false]):null;
    $job['source_access']=is_array($access)?$access:[];mozzy_assistance_restore_job_save($job);
}

function mozzy_assistance_restore_reconcile_access($job)
{
    if(empty($job['health_verified']))throw new RuntimeException('Verify the restored users before assigning recovery access.');
    $source=(array)($job['source_access']??[]);$owner=(int)($source['owner']??0);
    if(!$owner||!user_can($owner,'manage_options')){
        $admins=get_users(['role'=>'administrator','orderby'=>'ID','order'=>'ASC','number'=>1,'fields'=>'ID']);
        $owner=$admins?(int)$admins[0]:0;
    }
    if(!$owner)throw new RuntimeException('No restored administrator can own Geckada recovery access.');
    $grants=[];
    foreach((array)($source['administrators']??[])as$id=>$sections){
        if((int)$id!==$owner&&user_can((int)$id,'manage_options'))$grants[(int)$id]=array_values(array_intersect(array_filter((array)$sections,'is_string'),['branding','backups','tuner']));
    }
    update_option('mozzy_assistance_access',['owner'=>$owner,'administrators'=>$grants],false);
}

function mozzy_assistance_restore_verify_safety($backup)
{
    $files=array_merge([['filename'=>$backup['filename']??'','sha256'=>$backup['sha256']??'']],$backup['set_parts']??[]);
    foreach($files as$file){
        $name=$file['filename']??'';$hash=$file['sha256']??'';
        $path=is_string($name)&&basename($name)===$name?mozzy_assistance_backup_existing_file($name):false;
        if(!$path||is_link($path)||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!hash_equals($hash,hash_file('sha256',$path)))throw new RuntimeException('The local safety backup failed its integrity check. No replacement was started.');
    }
}
