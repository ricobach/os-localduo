<?php
/**
 * Manual LocalDuo theme management. Never runs during installation.
 * Copies the selected theme, adds a JS loader, and can switch back.
 */
require_once 'config.inc';
require_once 'util.inc'; // write_config() calls shell_safe() for revision metadata.

$operation = $argv[1] ?? '';
// The requested base theme is a validated positional configd parameter.
$requestedSource = $argv[2] ?? null;
$root = '/usr/local/opnsense/www/themes';
$marker = '/* LOCALDUO MANAGED THEME */';
$metadata = '.localduo-source.json';
global $config;

function respond($ok, $state, $message, $extra = [])
{
    echo json_encode(array_merge(['status' => $ok ? 'ok' : 'failed', 'state' => $state, 'message' => $message], $extra), JSON_UNESCAPED_SLASHES) . "\n";
    // configd drops stdout from nonzero-exit scripts and returns 'Execute error'.
    // Expected validation failures must remain structured, visible API results.
    exit(0);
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
/**
 * Delete only verified managed copies; refuse symlinks, special files and
 * anything outside the configured theme root. Never delete the active theme.
 * Return failure rather than attempting to traverse unknown entries.
 */
function removeUnusedManagedTheme($root, $name, $active)
{
    if (!validName($name) || substr($name, -9) !== '-localduo' || $name === $active) {
        throw new RuntimeException('Theme is active or has an invalid name');
    }
    $path = $root . '/' . $name;
    if (is_link($path) || !is_dir($path) || !managed($path)) {
        throw new RuntimeException('Theme is not a verified LocalDuo-managed copy');
    }
    $resolvedRoot = realpath($root);
    $resolved = realpath($path);
    if ($resolvedRoot === false || $resolved === false ||
        dirname($resolved) !== $resolvedRoot) {
        throw new RuntimeException('Theme path is outside the theme directory');
    }
    // Complete a preflight before modifying anything. Refuse symlinks and
    // special filesystem entries, including nested entries.
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        if ($entry->isLink() || (!$entry->isDir() && !$entry->isFile())) {
            throw new RuntimeException('Unsafe entry in theme directory');
        }
        $realEntry = realpath($entry->getPathname());
        if ($realEntry === false || strpos($realEntry, $resolved . '/') !== 0) {
            throw new RuntimeException('Theme entry resolves outside managed directory');
        }
    }
    // New iterator: avoid relying on an exhausted preflight traversal.
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        $pathName = $entry->getPathname();
        $ok = $entry->isDir() ? rmdir($pathName) : unlink($pathName);
        if (!$ok) { throw new RuntimeException('Unable to remove theme entry'); }
    }
    if (!rmdir($resolved)) { throw new RuntimeException('Unable to remove theme directory'); }
}

if (!in_array($operation, ['status', 'create', 'activate', 'restore', 'cleanup'], true)) {
    respond(false, 'unsupported', 'Unsupported theme operation');
}
if (!is_dir($root) || !is_readable($root)) {
    respond(false, 'unsupported', 'OPNsense theme directory not found');
}
$current = selectedTheme();
if (!validName($current)) { respond(false, 'unsupported', 'Invalid selected theme name'); }
$currentPath = $root . '/' . $current;
if (!is_dir($currentPath) || is_link($currentPath)) {
    respond(false, 'unsupported', 'Selected theme directory unavailable');
}
$activeManaged = managed($currentPath);
$activeSource = $activeManaged
    ? (json_decode((string)file_get_contents($currentPath . '/' . $metadata), true)['source'] ?? '')
    : $current;
if (!validName($activeSource)) { respond(false, 'unsupported', 'Invalid original theme'); }

// Installed source themes are discovered just like OPNsense's theme selector.
// Exclude generated LocalDuo themes, symlinks, and directories without assets.
$themes = [];
foreach (scandir($root) ?: [] as $name) {
    if (!validName($name) || substr($name, -9) === '-localduo') { continue; }
    $path = $root . '/' . $name;
    if (!is_dir($path) || is_link($path) || !is_dir($path . '/build')) { continue; }
    if (managed($path)) { continue; }
    $generated = $name . '-localduo';
    $generatedPath = $root . '/' . $generated;
    $created = managed($generatedPath);
    $themes[] = [
        'name' => $name,
        'generated' => $generated,
        'created' => $created,
        'loader_ready' => $created && hasLoader($generatedPath),
        'active' => $current === $generated
    ];
}
usort($themes, function ($a, $b) { return strnatcasecmp($a['name'], $b['name']); });

// Inventory of *verified* generated copies, including those whose original
// source theme was subsequently uninstalled. Exclude the active theme always.
$managedCopies = [];
foreach (scandir($root) ?: [] as $name) {
    if (!validName($name) || substr($name, -9) !== '-localduo') { continue; }
    $path = $root . '/' . $name;
    if (is_link($path) || !is_dir($path) || !managed($path)) { continue; }
    $managedCopies[] = $name;
}
sort($managedCopies, SORT_STRING);
$unusedCopies = array_values(array_filter($managedCopies, function ($name) use ($current) {
    return $name !== $current;
}));

if ($operation === 'status') {
    respond(true, $activeManaged ? 'active' : 'inactive', 'Theme status retrieved', [
        'current' => $current,
        'active_source' => $activeSource,
        'active_source_available' => in_array($activeSource, array_column($themes, 'name'), true),
        'active_managed' => $activeManaged,
        'themes' => $themes,
        'managed_copies' => $managedCopies,
        'unused_copies' => $unusedCopies,
        'unused_count' => count($unusedCopies)
    ]);
}
if ($operation === 'cleanup') {
    // Cleanup is intentionally an explicit command; never run it during a
    // package install, upgrade, source change or theme restoration.
    $removed = [];
    $failed = [];
    foreach ($unusedCopies as $name) {
        try {
            // Revalidate ownership and active state immediately before deletion.
            removeUnusedManagedTheme($root, $name, selectedTheme());
            $removed[] = $name;
        } catch (Throwable $e) {
            // Do not leak absolute filesystem paths into the browser.
            $failed[] = $name;
            syslog(LOG_WARNING, 'LocalDuo: unable to remove unused managed theme ' . $name);
        }
    }
    $message = count($removed) . ' unused Duo theme(s) removed';
    if ($failed) { $message .= '; ' . count($failed) . ' could not be removed (check system log)'; }
    respond(!$failed, $failed ? 'partial' : 'cleaned', $message, [
        'removed' => $removed,
        'failed' => $failed,
        'protected' => $activeManaged ? $current : null
    ]);
}

if ($operation === 'restore') {
    if (!$activeManaged) {
        respond(true, 'restored', 'Original theme already selected', [
            'current' => $current, 'source' => $activeSource
        ]);
    }
    $sourcePath = $root . '/' . $activeSource;
    if (!is_dir($sourcePath) || is_link($sourcePath)) {
        respond(false, 'unsupported', 'Original theme is unavailable');
    }
    $config['theme'] = $activeSource;
    $saved = write_config('LocalDuo: restore original theme');
    if ($saved === false || $saved === -1 || ($config['theme'] ?? null) !== $activeSource) {
        respond(false, 'unsupported', 'Unable to save original theme selection');
    }
    respond(true, 'restored', 'Original theme restored', [
        'current' => $activeSource, 'source' => $activeSource
    ]);
}

// Creation/activation target is chosen explicitly; never accept arbitrary paths.
$source = $requestedSource ?? $activeSource;
if (!validName($source) || substr($source, -9) === '-localduo') {
    respond(false, 'unsupported', 'Invalid source theme');
}
$available = false;
foreach ($themes as $theme) {
    if ($theme['name'] === $source) { $available = true; break; }
}
if (!$available) { respond(false, 'unsupported', 'Source theme is not installed or is not supported'); }
$sourcePath = $root . '/' . $source;
$destinationName = $source . '-localduo';
$destination = $root . '/' . $destinationName;
if ($operation === 'create') {
    if (file_exists($destination)) {
        if (!managed($destination) || is_link($destination)) {
            respond(false, 'unsupported', 'Destination exists and is not managed by LocalDuo');
        }
        try {
            ensureLoader($destination);
        } catch (Throwable $e) {
            respond(false, 'unsupported', 'Unable to repair theme loader: ' . $e->getMessage());
        }
        respond(true, $current === $destinationName ? 'active' : 'created',
            'Existing Duo theme checked and loader repaired if necessary', [
                'generated' => $destinationName, 'source' => $source
            ]);
    }
    try {
        copyTheme($sourcePath, $destination);
        if (file_put_contents($destination . '/' . $metadata, json_encode(['source' => $source]), LOCK_EX) === false) {
            throw new RuntimeException('Unable to save managed theme metadata');
        }
        ensureLoader($destination, true);
    } catch (Throwable $e) {
        removeTheme($destination);
        respond(false, 'unsupported', 'Theme copy failed: ' . $e->getMessage());
    }
    respond(true, 'created', 'Duo theme created; activate it separately', [
        'generated' => $destinationName, 'source' => $source
    ]);
}
if (!managed($destination)) {
    respond(false, 'unsupported', 'Create the selected Duo theme first');
}
try {
    ensureLoader($destination);
} catch (Throwable $e) {
    respond(false, 'unsupported', 'Cannot activate theme: ' . $e->getMessage());
}
if ($current === $destinationName) {
    respond(true, 'active', 'Selected Duo theme is already active', [
        'current' => $current, 'source' => $source
    ]);
}
$config['theme'] = $destinationName;
$saved = write_config('LocalDuo: activate copied theme');
if ($saved === false || $saved === -1 || ($config['theme'] ?? null) !== $destinationName) {
    respond(false, 'unsupported', 'Unable to save Duo theme selection');
}
respond(true, 'active', 'Selected Duo theme activated', [
    'current' => $destinationName, 'source' => $source
]);
