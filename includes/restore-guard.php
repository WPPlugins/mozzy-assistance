<?php
/** Geckada restore worker isolation. Installed temporarily as a must-use plugin. */
defined('ABSPATH') || exit;
$geckada_control_path = '{{GECKADA_RESTORE_CONTROL}}';
$geckada_control = is_file($geckada_control_path) ? json_decode((string)file_get_contents($geckada_control_path),true) : null;
if (!is_array($geckada_control) || empty($geckada_control['plugin'])) return;
$geckada_script = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
$geckada_action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? $_REQUEST['action'] : '';
$geckada_worker = (defined('DOING_CRON') && DOING_CRON) || (defined('WP_CLI') && WP_CLI)
    || ($geckada_script==='admin-ajax.php' && in_array($geckada_action,['mozzy_assistance_restore_progress','mozzy_assistance_import','mozzy_assistance_backup_progress','mozzy_assistance_backup_resume_batch'],true))
    || ($geckada_script==='admin.php' && in_array($_GET['page']??'',['geckada-restore','geckada-backups','mozzy-assistance-restore','mozzy-assistance-backups'],true));
// A failed restore retains the public hold while allowing WordPress's authenticated
// plugin updater to install a recovery fix. Core still checks capabilities and nonces.
$geckada_failed = is_file(dirname($geckada_control_path).'/.restore-site.lock')
    && !(glob(dirname($geckada_control_path).'/.restore-*.state.json') ?: []);
if ($geckada_failed && in_array($geckada_script,['plugins.php','plugin-install.php','update.php'],true)) $geckada_worker=true;
if ($geckada_failed && $geckada_script==='admin-post.php' && in_array($geckada_action,['mozzy_assistance_backup_download','mozzy_assistance_bundle_download','mozzy_assistance_backup_diagnostics'],true)) $geckada_worker=true;
// Recovery forms validate ownership and their own nonces after WordPress loads.
if ($geckada_script==='admin-post.php' && in_array($geckada_action,['mozzy_assistance_restore_start','mozzy_assistance_restore_job_action'],true)) $geckada_worker=true;
$geckada_probe = false;
$geckada_probe_token = $_SERVER['HTTP_X_GECKADA_RESTORE_PROBE'] ?? '';
if (is_string($geckada_probe_token) && preg_match('/^[a-f0-9]{64}$/D',$geckada_probe_token) && ($_SERVER['REQUEST_METHOD']??'')==='GET') {
    foreach (glob(dirname($geckada_control_path).'/.restore-*.state.json') ?: [] as $geckada_state_path) {
        $geckada_state = json_decode((string)file_get_contents($geckada_state_path),true);
        if (is_array($geckada_state) && ($geckada_state['phase']??'')==='health' && ($geckada_state['probe_expires']??0)>time()
            && hash_equals($geckada_state['probe_hash']??'',hash('sha256',$geckada_probe_token)) && in_array($_SERVER['REQUEST_URI']??'',$geckada_state['probe_uris']??[],true)) {$geckada_probe=true;break;}
    }
}
if (!$geckada_worker && !$geckada_probe && $geckada_script!=='wp-login.php') {
    http_response_code(503);header('Retry-After: 300');header('Cache-Control: no-store, max-age=0');
    echo '<!doctype html><title>Restore in progress</title><p>This website is being restored. Please try again shortly.</p>';exit;
}
if (!$geckada_worker || $geckada_probe) return;
// Keep the actual restored settings available for structural validation in the isolated worker.
$geckada_stylesheet=get_option('stylesheet','');$geckada_template=get_option('template','');
$GLOBALS['geckada_restore_original_options']=['active_plugins'=>get_option('active_plugins',[]),'stylesheet'=>$geckada_stylesheet,'template'=>$geckada_template,'theme_root'=>get_theme_root($geckada_stylesheet),'theme_roots'=>[$geckada_stylesheet=>get_theme_root($geckada_stylesheet),$geckada_template=>get_theme_root($geckada_template)]];
add_filter('option_active_plugins',function()use($geckada_control){return [$geckada_control['plugin']];},PHP_INT_MAX);
if (!empty($geckada_control['theme_root']) && is_dir($geckada_control['theme_root'])) {
    register_theme_directory($geckada_control['theme_root']);
    add_filter('pre_option_stylesheet',function(){return 'geckada-recovery';},PHP_INT_MAX);
    add_filter('pre_option_template',function(){return 'geckada-recovery';},PHP_INT_MAX);
}
