<?php
/** Verify the restored runtime through narrowly scoped, uncached loopback requests. */
defined('ABSPATH') || exit;

function mozzy_assistance_restore_probe_allowed($job)
{
    $token=$_SERVER['HTTP_X_GECKADA_RESTORE_PROBE']??'';
    return is_array($job) && ($job['phase']??'')==='health' && ($_SERVER['REQUEST_METHOD']??'')==='GET'
        && is_string($token) && preg_match('/^[a-f0-9]{64}$/D',$token) && ($job['probe_expires']??0)>time()
        && hash_equals($job['probe_hash']??'',hash('sha256',$token))
        && in_array($_SERVER['REQUEST_URI']??'', $job['probe_uris']??[], true);
}

function mozzy_assistance_restore_probe_response()
{
    $job=mozzy_assistance_restore_job();
    if (!mozzy_assistance_restore_probe_allowed($job)) return;
    nocache_headers();
    $digest=hash('sha256',$_SERVER['HTTP_X_GECKADA_RESTORE_PROBE']);
    // REST retains valid JSON; normal pages prove execution reached shutdown without a fatal error.
    add_filter('rest_post_dispatch',function($response)use($digest){$response->header('X-Geckada-Restore-Probe',$digest);return $response;},PHP_INT_MAX);
    add_action('shutdown',function()use($digest){
        if (defined('REST_REQUEST')&&REST_REQUEST) return;
        $error=error_get_last();
        if ($error && in_array($error['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR,E_RECOVERABLE_ERROR],true)) return;
        if (http_response_code()!==false && http_response_code()!==200) return;
        echo '<!--geckada-restore-ok:'.esc_html($digest).'-->';
    },PHP_INT_MAX);
}
add_action('init','mozzy_assistance_restore_probe_response',-1100);

function mozzy_assistance_restore_verify_structure($job)
{
    global $wpdb;
    $tables=(array)$wpdb->get_col('SHOW TABLES');
    foreach (['options','users','usermeta','posts','postmeta','terms','term_taxonomy','term_relationships','termmeta','comments','commentmeta'] as $suffix) {
        if (!in_array($wpdb->prefix.$suffix,$tables,true)) throw new RuntimeException('Restored database is missing the '.$suffix.' table.');
    }
    $target=$job['target_url']??home_url('/');
    if (mozzy_assistance_restore_site_identity($target)==='' || mozzy_assistance_restore_site_identity(get_option('home',''))!==mozzy_assistance_restore_site_identity($target)
        || mozzy_assistance_restore_site_identity(get_option('siteurl',''))!==mozzy_assistance_restore_site_identity($job['migration']['target_wordpress_url']??site_url('/'))) throw new RuntimeException('Restored website URLs do not match this destination.');
    if (!get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])) throw new RuntimeException('The restored website has no administrator account.');
    foreach ((array)($GLOBALS['geckada_restore_original_options']['active_plugins']??get_option('active_plugins',[])) as $plugin) {
        if (!is_string($plugin)||strpos($plugin,'..')!==false||!is_file(WP_PLUGIN_DIR.'/'.$plugin)) throw new RuntimeException('An active plugin is missing from the restored website.');
    }
    $theme=wp_get_theme($GLOBALS['geckada_restore_original_options']['stylesheet']??'');
    if (!$theme->exists()||$theme->errors()||($theme->get('Template')&&!$theme->parent())) throw new RuntimeException('The restored active theme or parent theme is unavailable.');
}

function mozzy_assistance_restore_runtime_probe(&$job)
{
    $urls=[add_query_arg('geckada_restore_check',$job['id'],home_url('/')),add_query_arg('geckada_restore_check',$job['id'],site_url('/wp-login.php')),add_query_arg('geckada_restore_check',$job['id'],rest_url('/'))];
    $index=(int)($job['health_index']??0);
    if ($index>=count($urls)) return true;
    $token=bin2hex(random_bytes(32));
    $job['probe_hash']=hash('sha256',$token);$job['probe_expires']=time()+60;
    $job['probe_uris']=array_map(function($url){$p=wp_parse_url($url);return ($p['path']??'/').(isset($p['query'])?'?'.$p['query']:'');},$urls);
    mozzy_assistance_restore_job_save($job);
    $response=wp_remote_get($urls[$index],['timeout'=>15,'redirection'=>0,'limit_response_size'=>4*1024*1024,'headers'=>['X-Geckada-Restore-Probe'=>$token,'Cache-Control'=>'no-cache']]);
    $ok=!is_wp_error($response)&&wp_remote_retrieve_response_code($response)===200;
    $digest=hash('sha256',$token);
    if ($index===2) { $rest=$ok?json_decode(wp_remote_retrieve_body($response),true):null; $ok=$ok&&wp_remote_retrieve_header($response,'x-geckada-restore-probe')===$digest&&is_array($rest)&&in_array('wp/v2',$rest['namespaces']??[],true); }
    else $ok=$ok&&strpos(wp_remote_retrieve_body($response),'<!--geckada-restore-ok:'.$digest.'-->')!==false;
    if (!$ok) throw new RuntimeException(['Restored frontend','Restored login','Restored REST API'][$index].' verification failed. The site remains locked; check PHP errors, caching and loopback access.');
    $job['health_index']=$index+1;mozzy_assistance_restore_job_save($job);
    mozzy_assistance_restore_publish($job);mozzy_assistance_restore_schedule(1);
    return false;
}
