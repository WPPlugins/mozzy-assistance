<?php
/** Conservative checks of restored code before the destination is locked or modified. */
defined('ABSPATH') || exit;

function mozzy_assistance_restore_preflight_file($path, $relative, $wordpress)
{
    $extension=strtolower(pathinfo($relative,PATHINFO_EXTENSION));
    if (!in_array($extension,['php','css'],true)) return;
    if ($extension==='php') {
        if (filesize($path)>16*1024*1024) throw new RuntimeException('A PHP file is too large to validate safely: '.$relative);
        $contents=file_get_contents($path);
        if (!is_string($contents)) throw new RuntimeException('Cannot read staged PHP: '.$relative);
        try { token_get_all($contents,TOKEN_PARSE); }
        catch(ParseError $error){throw new RuntimeException('PHP '.PHP_VERSION.' cannot parse '.$relative.'. Choose a compatible backup or PHP version.');}
        $header=substr($contents,0,8192);
    } else $header=file_get_contents($path,false,null,0,8192);
    if (!preg_match('/^[ \t\/*#@]*(?:Plugin Name|Theme Name):/mi',(string)$header)) return;
    foreach (['Requires PHP'=>PHP_VERSION,'Requires at least'=>$wordpress] as $label=>$current) {
        if (preg_match('/^[ \t\/*#@]*'.preg_quote($label,'/').':\s*([0-9]+(?:\.[0-9]+){0,3})/mi',$header,$match)&&version_compare($current,$match[1],'<')) throw new RuntimeException($relative.' declares '.$label.' '.$match[1].'; the restored environment would use '.$current.'.');
    }
}

function mozzy_assistance_restore_preflight_wordpress($state)
{
    $path=$state['preview']['set_directory'].'/'.hash('sha256','site/wp-includes/version.php');
    if (is_file($path)) {
        $contents=file_get_contents($path,false,null,0,16384);
        if (preg_match('/\$wp_version\s*=\s*[\'"]([0-9][^\'"\s]*)[\'"]/',$contents,$match)) return $match[1];
        throw new RuntimeException('The backed-up WordPress version could not be determined.');
    }
    return get_bloginfo('version');
}
