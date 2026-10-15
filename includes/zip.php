<?php
/** ZIP backend selection, with a bounded WordPress PclZip fallback. */
defined('ABSPATH') || exit;

const MOZZY_ZIP_CREATE = 1;
const MOZZY_ZIP_OVERWRITE = 8;
const MOZZY_ZIP_CHECKCONS = 4;
const MOZZY_ZIP_CM_STORE = 0;
const MOZZY_ZIP_CM_DEFLATE = 8;

function mozzy_assistance_zip_available()
{
    return class_exists('ZipArchive') || (function_exists('gzdeflate') && is_readable(ABSPATH.'wp-admin/includes/class-pclzip.php'));
}

function mozzy_assistance_zip_native()
{
    return class_exists('ZipArchive') && apply_filters('mozzy_assistance_backup_native_zip', true);
}

function mozzy_assistance_zip_archive()
{
    if (mozzy_assistance_zip_native()) { return new ZipArchive; }
    if (! mozzy_assistance_zip_available()) { throw new RuntimeException('Neither PHP ZIP nor the WordPress ZIP fallback is available.'); }
    require_once ABSPATH.'wp-admin/includes/class-pclzip.php';
    return new Mozzy_Assistance_PclZip_Archive;
}

/** This adapter is private to Geckada; it does not replace another plugin's ZipArchive. */
class Mozzy_Assistance_PclZip_Archive
{
    public $numFiles = 0;
    private $archive;
    private $entries = [];
    private $pending = [];
    private $temporary = [];
    private $overwrite = false;
    private $temporary_directories = [];

    public function open($path, $flags = 0)
    {
        $this->archive = new PclZip($path);
        $this->overwrite = (bool) ($flags & MOZZY_ZIP_OVERWRITE);
        if (! $this->overwrite && is_file($path) && filesize($path) > 0) {
            $this->entries = $this->archive->listContent();
            if (! is_array($this->entries)) { return false; }
        } elseif (! ($flags & MOZZY_ZIP_CREATE) && ! $this->overwrite) {
            return false;
        }
        $this->numFiles = count($this->entries);
        return true;
    }

    public function addFromString($name, $contents)
    {
        $path = tempnam(get_temp_dir(), 'geckada-zip-');
        if ($path === false) { return false; }
        $this->temporary[] = $path;
        if (file_put_contents($path, $contents) !== strlen($contents)) { return false; }
        return $this->queue($path, $name);
    }

    public function addFile($path, $name, $offset = 0, $length = 0)
    {
        if ($offset === 0 && $length === 0) { return $this->queue($path, $name); }
        $segment = tempnam(get_temp_dir(), 'geckada-segment-');
        if ($segment === false) { return false; }
        $this->temporary[] = $segment;
        $source = fopen($path, 'rb');
        $target = fopen($segment, 'wb');
        if (! $source || ! $target) {
            if ($source) { fclose($source); }
            if ($target) { fclose($target); }
            return false;
        }
        try {
            if (fseek($source, $offset) !== 0 || stream_copy_to_stream($source, $target, $length) !== $length) { return false; }
        } finally { fclose($source); fclose($target); }
        return $this->queue($segment, $name);
    }

    private function queue($path, $name)
    {
        if (! is_file($path) || ! is_readable($path)) { return false; }
        $this->pending[$name] = [PCLZIP_ATT_FILE_NAME => $path, PCLZIP_ATT_FILE_NEW_FULL_NAME => $name];
        return true;
    }

    public function setCompressionName($name, $method, $level = 0)
    {
        // PclZip manages compression. New fallback parts are capped at 8 MiB.
        return isset($this->pending[$name]);
    }

    public function locateName($name)
    {
        foreach ($this->entries as $index => $entry) {
            if ($entry['stored_filename'] === $name) { return $index; }
        }
        return false;
    }

    public function statIndex($index)
    {
        if (! isset($this->entries[$index])) { return false; }
        $entry = $this->entries[$index];
        return ['name' => $entry['stored_filename'], 'size' => $entry['size'], 'comp_size' => $entry['compressed_size'], 'crc' => $entry['crc'], 'mtime' => $entry['mtime']];
    }

    public function statName($name)
    {
        $index = $this->locateName($name);
        return $index === false ? false : $this->statIndex($index);
    }

    public function getFromName($name)
    {
        $index = $this->locateName($name);
        if ($index === false || $this->entries[$index]['size'] > 64 * 1024 * 1024) { return false; }
        $files = $this->archive->extractByIndex($index, PCLZIP_OPT_EXTRACT_AS_STRING);
        $contents = is_array($files) ? ($files[0]['content'] ?? false) : false;
        if (! is_string($contents) || strlen($contents) !== $this->entries[$index]['size']
            || sprintf('%08x', $this->entries[$index]['crc']) !== hash('crc32b', $contents)) { return false; }
        return $contents;
    }

    public function getStream($name)
    {
        $index = $this->locateName($name);
        if ($index === false || $this->entries[$index]['size'] > 128 * 1024 * 1024) return false;
        $directory = tempnam(get_temp_dir(), 'geckada-read-');
        if ($directory === false) return false;
        unlink($directory);
        if (! mkdir($directory, 0700)) return false;
        $this->temporary_directories[] = $directory;
        $files = $this->archive->extractByIndex($index, PCLZIP_OPT_PATH, $directory, PCLZIP_OPT_REMOVE_ALL_PATH);
        $path = $directory.'/'.basename($name);
        $this->temporary[] = $path;
        if (! is_array($files) || ! is_file($path) || is_link($path) || filesize($path) !== $this->entries[$index]['size'] || sprintf('%08x', $this->entries[$index]['crc']) !== hash_file('crc32b', $path)) return false;
        return fopen($path, 'rb');
    }

    public function close()
    {
        try {
            if (! $this->pending) { return true; }
            $files = array_values($this->pending);
            $result = $this->overwrite ? $this->archive->create($files) : $this->archive->add($files);
            $this->pending = [];
            if (! is_array($result) || count($result) !== count($files)) { return false; }
            foreach ($result as $entry) { if ($entry['status'] !== 'ok') { return false; } }
            return true;
        } finally {
            foreach ($this->temporary as $path) { if (is_file($path)) { unlink($path); } }
            $this->temporary = [];
            foreach ($this->temporary_directories as $directory) { @rmdir($directory); }
            $this->temporary_directories = [];
        }
    }

    public function __destruct()
    {
        foreach ($this->temporary as $path) { if (is_file($path)) { unlink($path); } }
        foreach ($this->temporary_directories as $directory) { @rmdir($directory); }
    }
}
