<?php

declare(strict_types=1);

namespace CpanelKit;

/** A refusal or failure whose message is safe to show to the user. */
final class Refused extends \RuntimeException
{
}

/** Turn backslashes into slashes and drop trailing slashes. */
function slashes(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $trimmed = rtrim($path, '/');
    return $trimmed === '' && $path !== '' ? '/' : $trimmed;
}

/** Key used to compare two paths on this system. */
function pathKey(string $path): string
{
    return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
}

/** True when $path is $dir or lies inside it. Both must already be resolved. */
function isWithin(string $path, string $dir): bool
{
    $path = pathKey($path);
    $dir = rtrim(pathKey($dir), '/');
    return $path === $dir || str_starts_with($path, $dir . '/');
}

function isAbsolute(string $path): bool
{
    return str_starts_with($path, '/') || (PHP_OS_FAMILY === 'Windows' && preg_match('~^[A-Za-z]:/~', $path) === 1);
}

/** Reject control characters and "." or ".." segments. */
function assertCleanPath(string $path, string $what): void
{
    if ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
        throw new Refused("$what is empty or contains control characters.");
    }
    foreach (explode('/', $path) as $part) {
        if ($part === '.' || $part === '..') {
            throw new Refused("$what must not contain \".\" or \"..\": $path");
        }
    }
}

function realDir(string $path, string $what): string
{
    $real = $path === '' ? false : realpath($path);
    if ($real === false || !is_dir($real)) {
        throw new Refused("$what is not an existing folder: $path");
    }
    return slashes($real);
}

/**
 * Resolve a folder that may not exist yet: resolve the nearest existing
 * parent, then append the rest.
 */
function resolveLoose(string $path, string $what): string
{
    $path = slashes($path);
    if (!isAbsolute($path)) {
        $path = slashes((string) getcwd()) . '/' . $path;
    }
    assertCleanPath($path, $what);
    $rest = [];
    while (!file_exists($path) && !is_link($path)) {
        $parent = slashes(dirname($path));
        if ($parent === $path) {
            break;
        }
        array_unshift($rest, basename($path));
        $path = $parent;
    }
    $real = realpath($path);
    if ($real === false || !is_dir($real)) {
        throw new Refused("$what cannot be resolved: $path");
    }
    return $rest === [] ? slashes($real) : rtrim(slashes($real), '/') . '/' . implode('/', $rest);
}

function hashFile(string $path): string
{
    $hash = @hash_file('sha256', $path);
    if ($hash === false) {
        throw new Refused("Cannot read file: $path");
    }
    return $hash;
}

function randomId(int $bytes = 4): string
{
    return bin2hex(random_bytes($bytes));
}

function makeDir(string $path, int $mode = 0755): void
{
    if (is_dir($path)) {
        return;
    }
    if (!@mkdir($path, $mode, true) && !is_dir($path)) {
        throw new Refused("Cannot create folder: $path");
    }
}

/** @return list<string> Names in a folder, without "." and "..". */
function listNames(string $dir): array
{
    clearstatcache(true, $dir);
    if (!is_dir($dir)) {
        return [];
    }
    return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
}

/** Write a file through a temporary file and a rename, so it is never half written. */
function writeJson(string $path, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $temp = $path . '.' . randomId() . '.tmp';
    if (@file_put_contents($temp, $json) !== strlen($json) || !@rename($temp, $path)) {
        @unlink($temp);
        throw new Refused("Cannot write file: $path");
    }
}

function readJson(string $path): ?array
{
    clearstatcache(true, $path);
    if (!file_exists($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        throw new Refused("State file is damaged: $path");
    }
    return $data;
}

/** Delete a folder this tool created. Links are removed, never followed. */
function removeTree(string $path): void
{
    clearstatcache(true, $path);
    if (is_link($path)) {
        // chmod() would follow the link and change the file it points to.
        if (!@unlink($path)) {
            @rmdir($path);
        }
        return;
    }
    if (is_file($path)) {
        @chmod($path, 0600);
        if (!@unlink($path)) {
            @rmdir($path);
        }
        return;
    }
    if (!is_dir($path)) {
        // On Windows a junction whose target is gone is neither file nor folder.
        @rmdir($path);
        return;
    }
    $real = realpath($path);
    $parent = realpath(dirname($path));
    // A junction or mount that points elsewhere is removed as a link only.
    if ($real !== false && $parent !== false
        && pathKey(slashes($real)) !== pathKey(rtrim(slashes($parent), '/') . '/' . basename($path))) {
        @rmdir($path);
        return;
    }
    foreach (listNames($path) as $name) {
        removeTree($path . '/' . $name);
    }
    @rmdir($path);
}
