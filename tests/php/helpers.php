<?php

declare(strict_types=1);

namespace CpanelKit\Tests;

require __DIR__ . '/../../php/src/deploy.php';
require __DIR__ . '/../../php/src/drill.php';

use CpanelKit\Deployer;
use CpanelKit\Refused;

final class Registry
{
    /** @var list<array{0:string, 1:callable}> */
    public static array $tests = [];
    /** @var list<string> */
    public static array $folders = [];
}

function test(string $name, callable $body): void
{
    Registry::$tests[] = [$name, $body];
}

function run(): int
{
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if (error_reporting() & $level) {
            throw new \ErrorException($message, 0, $level, $file, $line);
        }
        return false;
    });
    $failed = 0;
    foreach (Registry::$tests as [$name, $body]) {
        try {
            $body();
            echo "ok    $name\n";
        } catch (\Throwable $error) {
            $failed++;
            echo "FAIL  $name\n      {$error->getMessage()} ({$error->getFile()}:{$error->getLine()})\n";
        } finally {
            foreach (Registry::$folders as $folder) {
                \CpanelKit\removeTree($folder);
            }
            Registry::$folders = [];
        }
    }
    $total = count(Registry::$tests);
    echo "\n" . ($total - $failed) . " passed, $failed failed, $total tests\n";
    return $failed === 0 ? 0 : 1;
}

function same(mixed $expected, mixed $actual, string $what = 'value'): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$what: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function ok(bool $condition, string $what): void
{
    if (!$condition) {
        throw new \RuntimeException("Not true: $what");
    }
}

function refuses(callable $body, string $pattern): void
{
    try {
        $body();
    } catch (Refused $error) {
        ok(preg_match($pattern, $error->getMessage()) === 1, "message \"{$error->getMessage()}\" matches $pattern");
        return;
    }
    throw new \RuntimeException("Expected a refusal matching $pattern");
}

function tempDir(): string
{
    $dir = \CpanelKit\slashes((string) realpath(sys_get_temp_dir())) . '/cpk-test-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    Registry::$folders[] = $dir;
    return $dir;
}

/** @param array<string, string> $files */
function put(string $root, array $files): void
{
    foreach ($files as $name => $content) {
        $path = "$root/$name";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $content);
    }
}

/** @return array<string, string> Every file and folder under a folder, with file contents. */
function snapshot(string $root): array
{
    $found = [];
    $walk = function (string $dir, string $prefix) use (&$walk, &$found): void {
        foreach (\CpanelKit\listNames($dir) as $name) {
            $path = "$dir/$name";
            if (is_dir($path)) {
                $found["$prefix$name/"] = '';
                $walk($path, "$prefix$name/");
            } else {
                $found["$prefix$name"] = file_get_contents($path);
            }
        }
    };
    $walk($root, '');
    ksort($found, SORT_STRING);
    return $found;
}

/** A symlink, or on Windows a junction, which needs no special rights. */
function linkDir(string $to, string $link): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        $command = 'cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', $link)) . ' ' . escapeshellarg(str_replace('/', '\\', $to));
        exec($command . ' 2>&1', $out, $code);
        same(0, $code, 'mklink: ' . implode(' ', $out));
    } else {
        symlink($to, $link);
    }
}

/**
 * A pretend account: home/public_html and a source folder outside the home.
 *
 * @return array{home:string, web:string, src:string, root:string}
 */
function account(): array
{
    $root = tempDir();
    foreach (["$root/home/public_html", "$root/src"] as $dir) {
        mkdir($dir, 0755, true);
    }
    return ['home' => "$root/home", 'web' => "$root/home/public_html", 'src' => "$root/src", 'root' => $root];
}

function deployer(array $account, array $extra = []): Deployer
{
    return new Deployer($extra + ['home' => $account['home'], 'target' => 'public_html']);
}

/** One ustar entry. Type "0" file, "5" folder, "2" symlink, "L" long name. */
function tarEntry(string $name, string $data = '', string $type = '0', string $linkName = ''): string
{
    // Names over 100 bytes (long temp paths) need a long name record first.
    $long = '';
    if (strlen($name) > 100) {
        $long = tarEntry('././@LongLink', "$name\0", 'L');
        $name = substr($name, 0, 100);
    }
    $header = str_pad($name, 100, "\0") . "0000644\0" . "0000000\0" . "0000000\0"
        . sprintf("%011o\0", strlen($data)) . "00000000000\0" . '        ' . $type
        . str_pad($linkName, 100, "\0") . "ustar\0" . '00';
    $header = str_pad($header, 512, "\0");
    $header = substr_replace($header, sprintf("%06o\0 ", array_sum(unpack('C*', $header))), 148, 8);
    return $long . $header . $data . str_repeat("\0", (512 - strlen($data) % 512) % 512);
}

/** @param list<string> $entries */
function tarFile(string $path, array $entries, bool $gzip = true): string
{
    $data = implode('', $entries) . str_repeat("\0", 1024);
    file_put_contents($path, $gzip ? gzencode($data) : $data);
    return $path;
}
