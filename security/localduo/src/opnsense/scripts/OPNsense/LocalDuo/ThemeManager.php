<?php
/**
 * Manual LocalDuo theme management. Never runs during installation.
 * Copies the selected theme, adds a JS loader, and can switch back.
 */
require_once 'config.inc';
require_once 'util.inc'; // write_config() calls shell_safe() for revision metadata.

$operation = $argv[1] ?? '';
$root = '/usr/local/opnsense/www/themes';
$marker = '/* LOCALDUO MANAGED THEME */';
$metadata = '.localduo-source.json';
global $config;

function respond($ok, $state, $message, $extra = [])
{
    echo json_encode(array_merge(['status' => $ok ? 'ok' : 'failed', 'state' => $state, 'message' => $message], $extra), JSON_UNESCAPED_SLASHES) . "\n";
    exit($ok ? 0 : 1);
}
function validName($name) { return is_string($name) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $name); }
function selectedTheme()
{
    global $config;
    return (string)($config['theme'] ?? 'opnsense');
}
function hasLoader($path)
{
    $js = $path . '/build/js/theme.js';
    return is_file($js) && !is_link($js) &&
        strpos((string)file_get_contents($js), '/* LOCALDUO MANAGED THEME */') !== false;
}
function managed($path)
{
    // Recognize previously created themes using the incorrect /js/theme.js
    // location, so administrators can repair them without deleting anything.
    $legacy = $path . '/js/theme.js';
    $metadata = $path . '/.localduo-source.json';
    if (!is_file($metadata) || is_link($metadata)) { return false; }
    $info = json_decode((string)file_get_contents($metadata), true);
    if (!is_array($info) || !validName($info['source'] ?? null) ||
        basename($path) !== $info['source'] . '-localduo') { return false; }
    return hasLoader($path) ||
        (is_file($legacy) && !is_link($legacy) &&
         strpos((string)file_get_contents($legacy), '/* LOCALDUO MANAGED THEME */') !== false);
}
function ensureLoader($destination, $fresh = false)
{
    // OPNsense 26.7 resolves /js/theme.js against themes/<name>/build/.
    // Writing themes/<name>/js/theme.js does not load it on the login page.
    global $marker;
    $info = json_decode((string)@file_get_contents($destination . '/.localduo-source.json'), true);
    if (!is_array($info) || !validName($info['source'] ?? null) ||
        basename($destination) !== $info['source'] . '-localduo' ||
        (!$fresh && !managed($destination))) {
        throw new RuntimeException('Theme is not managed by LocalDuo');
    }
    $build = $destination . '/build';
    $dir = $build . '/js';
    $js = $dir . '/theme.js';
    foreach ([$build, $dir, $js] as $path) {
        if (is_link($path)) { throw new RuntimeException('Refusing to follow theme asset symlink'); }
    }
    if (!is_dir($build)) { throw new RuntimeException('Theme build directory is missing'); }
    if (!is_dir($dir) && !mkdir($dir, 0755)) {
        throw new RuntimeException('Cannot create theme build/js directory');
    }
    if (hasLoader($destination)) { return; }
    if (file_exists($js) && !is_file($js)) {
        throw new RuntimeException('Unexpected theme.js path');
    }
    $loader = "\n" . $marker . "\n" .
        "(function(){if(document.querySelector('script[data-localduo-theme-loader]'))return;" .
        "var s=document.createElement('script');s.src='/ui/js/localduo-login.js';" .
        "s.setAttribute('data-localduo-theme-loader','1');document.head.appendChild(s);})();\n";
    if (file_put_contents($js, $loader, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Unable to install theme JavaScript loader');
    }
}
function copyTheme($source, $destination)
{
    if (!mkdir($destination, 0755)) { throw new RuntimeException('Unable to create theme directory'); }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $entry) {
        // Do not follow symlinks: reject to prevent copying unexpected paths.
        if ($entry->isLink()) { throw new RuntimeException('Theme contains a symlink; cannot safely copy'); }
        $relative = substr($entry->getPathname(), strlen($source) + 1);
        $target = $destination . '/' . $relative;
        if ($entry->isDir()) {
            if (!mkdir($target, $entry->getPerms() & 0777)) { throw new RuntimeException('Cannot create theme subdirectory'); }
        } elseif ($entry->isFile()) {
            if (!copy($entry->getPathname(), $target)) { throw new RuntimeException('Cannot copy theme file'); }
        } else {
            throw new RuntimeException('Unsupported theme entry');
        }
    }
}
function removeTheme($path)
{
    if (!is_dir($path) || is_link($path)) { return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $entry) {
        if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
        else { unlink($entry->getPathname()); }
    }
    rmdir($path);
}
if (!in_array($operation, ['status', 'create', 'activate', 'restore'], true)) {
    respond(false, 'unsupported', 'Unsupported theme operation');
}
if (!is_dir($root) || !is_readable($root)) {
    respond(false, 'unsupported', 'OPNsense theme directory not found');
}
$current = selectedTheme();
if (!validName($current)) { respond(false, 'unsupported', 'Invalid selected theme name'); }
$currentPath = $root . '/' . $current;
if (!is_dir($currentPath) || is_link($currentPath)) { respond(false, 'unsupported', 'Selected theme directory unavailable'); }
$isManaged = managed($currentPath);
$source = $isManaged ? json_decode((string)file_get_contents($currentPath . '/' . $metadata), true)['source'] ?? '' : $current;
if (!validName($source)) { respond(false, 'unsupported', 'Invalid original theme'); }
$destinationName = $source . '-localduo';
$destination = $root . '/' . $destinationName;
if ($operation === 'status') {
    $loaded = $isManaged && hasLoader($destination);
    $state = $isManaged ? ($loaded ? 'active' : 'created') : (managed($destination) ? 'created' : 'absent');
    $message = $isManaged && !$loaded
        ? 'Legacy Duo theme is selected but its loader is missing. Click Activate Duo Theme to repair it.'
        : 'Theme status retrieved';
    respond(true, $state, $message, [
        'current' => $current, 'source' => $source, 'generated' => $destinationName
    ]);
}
if ($operation === 'create') {
    if ($isManaged) { respond(true, 'active', 'Duo theme already active'); }
    if (file_exists($destination)) {
        if (!managed($destination)) { respond(false, 'unsupported', 'Destination exists and is not managed by LocalDuo'); }
        try {
            ensureLoader($destination);
        } catch (Throwable $e) {
            respond(false, 'unsupported', 'Unable to repair theme loader: ' . $e->getMessage());
        }
        respond(true, 'created', 'Duo theme repaired; activate it separately', ['generated' => $destinationName]);
    }
    $sourcePath = $root . '/' . $source;
    if (!is_dir($sourcePath) || is_link($sourcePath)) { respond(false, 'unsupported', 'Original theme not available'); }
    try {
        copyTheme($sourcePath, $destination);
        if (file_put_contents($destination . '/' . $metadata, json_encode(['source' => $source]), LOCK_EX) === false) {
            throw new RuntimeException('Unable to save managed theme metadata');
        }
        // Fresh copies have validated metadata but no loader yet.
        ensureLoader($destination, true);
    } catch (Throwable $e) {
        removeTheme($destination);
        respond(false, 'unsupported', 'Theme copy failed: ' . $e->getMessage());
    }
    respond(true, 'created', 'Duo theme created. Activate it separately.', ['generated' => $destinationName]);
}
if ($operation === 'activate') {
    if (!managed($destination)) { respond(false, 'unsupported', 'Create the Duo theme first'); }
    try {
        ensureLoader($destination);
    } catch (Throwable $e) {
        respond(false, 'unsupported', 'Cannot activate theme: ' . $e->getMessage());
    }
    if ($isManaged) { respond(true, 'active', 'Duo theme loader repaired and already selected'); }
    $config['theme'] = $destinationName;
    $saved = write_config('LocalDuo: activate copied theme');
    if ($saved === false || $saved === -1 || ($config['theme'] ?? null) !== $destinationName) {
        respond(false, 'unsupported', 'Unable to save Duo theme selection');
    }
    respond(true, 'active', 'Duo theme activated', ['source' => $source]);
}
if (!$isManaged) { respond(true, 'restored', 'Original theme already selected'); }
if (!is_dir($root . '/' . $source) || is_link($root . '/' . $source)) {
    respond(false, 'unsupported', 'Original theme is unavailable');
}
$config['theme'] = $source;
$saved = write_config('LocalDuo: restore original theme');
if ($saved === false || $saved === -1 || ($config['theme'] ?? null) !== $source) {
    respond(false, 'unsupported', 'Unable to save original theme selection');
}
respond(true, 'restored', 'Original theme restored', ['source' => $source]);
