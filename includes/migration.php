<?php
/** Portable SQL transformation without instantiating serialized PHP objects. */
defined('ABSPATH') || exit;

function mozzy_assistance_migration_context($manifest)
{
    global $wpdb;
    $source = rtrim((string) ($manifest['site_url'] ?? ''), '/');
    $target = rtrim(home_url('/'), '/');
    if (! filter_var($source, FILTER_VALIDATE_URL) || ! in_array(wp_parse_url($source, PHP_URL_SCHEME), ['http', 'https'], true)) {
        throw new RuntimeException('The backup source URL is invalid.');
    }
    return ['source_url' => $source, 'source_host' => strtolower(wp_parse_url($source, PHP_URL_HOST)),
        'target_url' => $target, 'target_wordpress_url' => rtrim(site_url('/'), '/'),
        'source_wordpress_url' => rtrim((string) ($manifest['wordpress_url'] ?? $source), '/'),
        'source_prefix' => (string) ($manifest['table_prefix'] ?? ''), 'target_prefix' => $wpdb->prefix,
        'supported_collations'=>method_exists($wpdb, 'get_col') ? (array) $wpdb->get_col('SHOW COLLATION') : [],
        'source_root' => rtrim((string) ($manifest['absolute_path'] ?? ''), '/'), 'target_root' => rtrim(ABSPATH, '/'),
        'source_roots' => array_intersect_key((array) ($manifest['roots'] ?? ['content_root'=>'wp-content', 'plugins_root'=>'wp-content/plugins', 'themes_root'=>'wp-content/themes', 'uploads_root'=>'wp-content/uploads']), array_flip(['content_root','plugins_root','themes_root','uploads_root'])),
        'target_roots' => ['content_root' => mozzy_assistance_backup_root_relative_path(WP_CONTENT_DIR),
            'plugins_root'=>mozzy_assistance_backup_root_relative_path(WP_PLUGIN_DIR),
            'themes_root'=>mozzy_assistance_backup_root_relative_path($GLOBALS['geckada_restore_original_options']['theme_root']??get_theme_root()),
            'uploads_root'=>mozzy_assistance_backup_root_relative_path(wp_upload_dir()['basedir'])]];
}

function mozzy_assistance_migration_replace_string($value, $context)
{
    $pairs = [];
    foreach (['source_wordpress_url'=>'target_wordpress_url', 'source_url'=>'target_url', 'source_root'=>'target_root'] as $from => $to) {
        if (empty($context[$from]) || $context[$from] === $context[$to]) continue;
        $pairs[$context[$from]] = $context[$to];
        $pairs[str_replace('/', '\\/', $context[$from])] = str_replace('/', '\\/', $context[$to]);
        if (strpos($context[$from], 'http') === 0) {
            foreach (['http', 'https'] as $scheme) {
                $old = preg_replace('~^https?~', $scheme, $context[$from]);
                $pairs[$old] = $context[$to];
                $pairs[str_replace('/', '\\/', $old)] = str_replace('/', '\\/', $context[$to]);
            }
        }
    }
    foreach (($context['source_roots'] ?? []) as $key => $root) {
        $mapped = $context['target_roots'][$key] ?? '';
        if (! is_string($root) || ! is_string($mapped) || $root === '' || $mapped === '') continue;
        foreach (['source_root'=>'target_root', 'source_wordpress_url'=>'target_wordpress_url'] as $from=>$to) {
            if (empty($context[$from])) continue;
            $old = rtrim($context[$from], '/').'/'.trim($root, '/');
            $new = rtrim($context[$to], '/').'/'.trim($mapped, '/');
            $pairs[$old] = $new; $pairs[str_replace('/', '\\/', $old)] = str_replace('/', '\\/', $new);
        }
    }
    uksort($pairs, function ($a, $b) { return strlen($b) - strlen($a); });
    $result = strtr($value, $pairs);
    foreach (['user_roles', 'capabilities', 'user_level'] as $suffix) {
        if ($value === $context['source_prefix'].$suffix) $result = $context['target_prefix'].$suffix;
    }
    return $result;
}

function mozzy_assistance_migration_value($value, $context, $depth = 0)
{
    if ($depth > 64) throw new RuntimeException('A database value exceeds the supported serialization depth.');
    // Parse serialized bytes directly: no unserialize(), wakeup hooks or object constructors.
    if (preg_match('/^(?:[aOsCE]:[0-9]+:|[bidrR]:|N;)/', $value)) {
        $position = 0;
        try {
            $result = mozzy_assistance_migration_serialized_token($value, $position, $context, $depth + 1);
            if ($position === strlen($value)) return $result;
        } catch (UnexpectedValueException $error) {
            // Text that resembles serialization is still ordinary text.
        }
    }
    return mozzy_assistance_migration_replace_string($value, $context);
}

function mozzy_assistance_migration_serialized_token($value, &$position, $context, $depth)
{
    if ($depth > 64) throw new RuntimeException('Serialized data is too deeply nested to migrate.');
    $tail = substr($value, $position);
    if (preg_match('/^(N;|[bidrR]:[^;]+;)/', $tail, $match)) { $position += strlen($match[0]); return $match[0]; }
    if (preg_match('/^([sE]):([0-9]+):"/', $tail, $match)) {
        $position += strlen($match[0]); $length = (int) $match[2];
        $text = substr($value, $position, $length); $position += $length;
        if (substr($value, $position, 2) !== '";') throw new UnexpectedValueException('Invalid serialized string.');
        $position += 2;
        $text = $match[1] === 's' ? mozzy_assistance_migration_value($text, $context, $depth + 1) : $text;
        return $match[1].':'.strlen($text).':"'.$text.'";';
    }
    if (preg_match('/^a:([0-9]+):\{/', $tail, $match)) {
        $position += strlen($match[0]); $result = $match[0]; $count = (int) $match[1];
    } elseif (preg_match('/^([OC]):([0-9]+):"/', $tail, $match)) {
        $position += strlen($match[0]); $class = substr($value, $position, (int) $match[2]); $position += (int) $match[2];
        if (! preg_match('/^":([0-9]+):\{/', substr($value, $position), $end)) throw new UnexpectedValueException('Invalid serialized object.');
        $position += strlen($end[0]); $count = (int) $end[1];
        $result = $match[0].$class.$end[0];
        if ($match[1] === 'C') {
            $payload = substr($value, $position, $count); $position += $count;
            if (mozzy_assistance_migration_replace_string($payload, $context) !== $payload) throw new RuntimeException('A custom serialized object needs a plugin-specific migration handler. No live data has been changed.');
            if (substr($value, $position++, 1) !== '}') throw new UnexpectedValueException('Invalid custom serialized object.');
            return $result.$payload.'}';
        }
    } else throw new UnexpectedValueException('Invalid serialization token.');
    if ($count > 1000000) throw new RuntimeException('Serialized data contains too many entries.');
    for ($i = 0; $i < $count * 2; $i++) $result .= mozzy_assistance_migration_serialized_token($value, $position, $context, $depth + 1);
    if (substr($value, $position++, 1) !== '}') throw new UnexpectedValueException('Invalid serialized collection.');
    return $result.'}';
}

function mozzy_assistance_migration_sql($statement, $context)
{
    if (in_array(trim($statement), ['SET NAMES utf8mb4;', 'SET FOREIGN_KEY_CHECKS=0;', 'SET FOREIGN_KEY_CHECKS=1;'], true)) return $statement;
    if (! preg_match('/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO|REPLACE INTO) `([A-Za-z0-9_]+)`/D', $statement, $match)) {
        throw new RuntimeException('The uploaded database contains unsupported SQL. Only Geckada table exports are accepted.');
    }
    $source = $context['source_prefix']; $target = $context['target_prefix'];
    if (! preg_match('/^[A-Za-z0-9_]+$/D', $source) || ! preg_match('/^[A-Za-z0-9_]+$/D', $target) || strpos($match[2], $source) !== 0) {
        throw new RuntimeException('A database table does not match the backup table prefix.');
    }
    $statement = substr_replace($statement, $target.substr($match[2], strlen($source)), strpos($statement, '`') + 1, strlen($match[2]));
    if (in_array($match[1], ['INSERT INTO', 'REPLACE INTO'], true)) {
        if (! preg_match('/^((?:INSERT|REPLACE) INTO `[A-Za-z0-9_]+` \((?:`[A-Za-z0-9_]+`,?)+\) VALUES \()(.*)(\);\s*)$/sD', $statement, $row)) throw new RuntimeException('An imported database row has an unsupported format.');
        if (! preg_match('/^(?:NULL|X\'[a-f0-9]*\')(?:,(?:NULL|X\'[a-f0-9]*\'))*$/iD', $row[2])) throw new RuntimeException('An imported row contains unsupported SQL values.');
        preg_match_all('/`([A-Za-z0-9_]+)`/', $row[1], $columns);
        array_shift($columns[1]);
        if (count(explode(',', $row[2])) !== count($columns[1])) throw new RuntimeException('An imported row has a mismatched column count.');
        $column_index = 0;
        $values = preg_replace_callback('/NULL|X\'([a-f0-9]*)\'/i', function ($match) use ($context, $columns, &$column_index) {
            $column = $columns[1][$column_index++];
            if ($match[0] === 'NULL' || strtolower($column) === 'guid') return $match[0];
            $value = hex2bin($match[1]);
            if ($value === false) throw new RuntimeException('An imported row contains invalid hexadecimal data.');
            return "X'".bin2hex(mozzy_assistance_migration_value($value, $context))."'";
        }, $row[2]);
        $statement = $row[1].$values.$row[3];
    } else {
        if (! empty($context['supported_collations'])) {
            preg_match_all('/\bCOLLATE(?:=|\s+)([A-Za-z0-9_]+)/i', $statement, $collations);
            foreach ($collations[1] as $collation) if (! in_array($collation, $context['supported_collations'], true)) throw new RuntimeException('The destination database does not support collation '.$collation.'. No live data has been changed.');
        }
        if ($match[1] === 'DROP TABLE IF EXISTS' && ! preg_match('/^DROP TABLE IF EXISTS `[A-Za-z0-9_]+`;\s*$/D', $statement)) throw new RuntimeException('The imported DROP statement is unsupported.');
        if ($match[1] === 'CREATE TABLE' && ! preg_match('/^CREATE TABLE `[A-Za-z0-9_]+` \(/', $statement)) throw new RuntimeException('The imported CREATE statement is unsupported.');
        // Reject SQL injected after a valid CREATE/DROP; quoted defaults can contain semicolons.
        $unquoted = preg_replace('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'/s', "''", $statement);
        if (preg_match('/;\s*\S/s', $unquoted)) throw new RuntimeException('An imported schema contains multiple SQL statements.');
        if (preg_match('/\b(?:SELECT|UNION|INTO OUTFILE|INTO DUMPFILE|TRIGGER|DEFINER|FEDERATED)\b/i', $unquoted)) throw new RuntimeException('The imported schema needs a migration handler for database dependencies.');
    }
    if ($match[1] === 'CREATE TABLE') $statement = preg_replace_callback('/REFERENCES `([A-Za-z0-9_]+)`/', function ($reference) use ($source, $target) {
        if ($reference[1] === $source.'options') throw new RuntimeException('A plugin uses foreign keys into the options table and needs a migration handler. No live data has been changed.');
        if (strpos($reference[1], $source) !== 0) throw new RuntimeException('A database dependency refers outside the backup table prefix.');
        return 'REFERENCES `'.$target.substr($reference[1], strlen($source)).'`';
    }, $statement);
    return $statement;
}

function mozzy_assistance_migration_read_statement($handle)
{
    $statement = '';
    while (($line = fgets($handle)) !== false) {
        if ($statement === '' && (trim($line) === '' || strpos(ltrim($line), '--') === 0)) continue;
        $statement .= $line;
        if (strlen($statement) > 64 * 1024 * 1024) throw new RuntimeException('A database statement exceeds the 64 MiB import limit.');
        if (preg_match('/;\s*$/', $line)) return $statement;
    }
    if (trim($statement) !== '') throw new RuntimeException('The database export ends with an incomplete statement.');
    return null;
}

function mozzy_assistance_migration_map_path($relative, $context)
{
    $pairs = [];
    foreach ($context['source_roots'] as $key => $source) {
        $target = $context['target_roots'][$key] ?? '';
        if ($source === '' || $target === '' || $source === false || $target === false) throw new RuntimeException('Migration requires WordPress content directories inside the installation root.');
        $pairs[trim($source, '/')] = trim($target, '/');
    }
    uksort($pairs, function ($a, $b) { return strlen($b) - strlen($a); });
    foreach ($pairs as $source => $target) if ($relative === $source || strpos($relative, $source.'/') === 0) return $target.substr($relative, strlen($source));
    return $relative;
}
