<?php

declare(strict_types=1);

namespace CpanelKit\Tests;

use CpanelKit\Deployer;

test('a dry run lists the changes and writes nothing', function () {
    $a = account();
    put($a['src'], ['index.php' => 'new', 'css/site.css' => 'body{}']);
    $before = snapshot($a['home']);
    $result = deployer($a)->deploy($a['src']);
    same(['create', 'create'], array_column($result['changes'], 'action'));
    same(false, $result['applied']);
    same($before, snapshot($a['home']), 'home folder');
});

test('apply creates files, skips excluded names and keeps a manifest', function () {
    $a = account();
    put($a['src'], [
        'index.php' => 'hello', 'a/b/c.txt' => 'deep', '.env' => 'SECRET=1', '.env.production' => 'SECRET=2',
        '.git/config' => 'x', 'a/node_modules/m.js' => 'x', '.cpanel.yml' => 'x', '.htaccess' => 'Options -Indexes',
    ]);
    $result = deployer($a)->deploy($a['src'], ['apply' => true]);
    same(true, $result['applied']);
    same(['.htaccess', 'a/', 'a/b/', 'a/b/c.txt', 'index.php'], array_keys(snapshot($a['web'])));
    $status = deployer($a)->status();
    same(3, $status['managed_files']);
    same($result['backup'], $status['rollback_would_undo']);
    ok(str_starts_with($status['state'], $a['home'] . '/.cpanel-kit/'), 'state is outside the web folder');
});

test('--exclude leaves a path alone, also when it was deployed before', function () {
    $a = account();
    put($a['src'], ['index.php' => '1', 'uploads/a.jpg' => 'img']);
    deployer($a)->deploy($a['src'], ['apply' => true]);
    unlink($a['src'] . '/uploads/a.jpg');
    $result = deployer($a, ['excludes' => ['uploads']])->deploy($a['src'], ['apply' => true]);
    same([], $result['changes']);
    ok(is_file($a['web'] . '/uploads/a.jpg'), 'excluded file is still there');
});

test('a file the tool did not deploy is replaced only with --adopt', function () {
    $a = account();
    put($a['web'], ['index.php' => 'old site', 'other.php' => 'mine']);
    put($a['src'], ['index.php' => 'new site']);
    $result = deployer($a)->deploy($a['src'], ['apply' => true]);
    same(false, $result['applied']);
    ok(str_contains($result['problems'][0], '--adopt'), 'tells how');
    same('old site', file_get_contents($a['web'] . '/index.php'));
    same(true, deployer($a)->deploy($a['src'], ['apply' => true, 'adopt' => true])['applied']);
    same('new site', file_get_contents($a['web'] . '/index.php'));
    same('mine', file_get_contents($a['web'] . '/other.php'));
});

test('identical files are not taken over without --adopt', function () {
    $a = account();
    put($a['web'], ['same.txt' => 'same']);
    put($a['src'], ['same.txt' => 'same', 'new.txt' => 'n']);
    deployer($a)->deploy($a['src'], ['apply' => true]);
    put($a['src'], ['same.txt' => 'changed']);
    $result = deployer($a)->deploy($a['src'], ['apply' => true]);
    ok(str_contains($result['problems'][0] ?? '', '--adopt'), 'asks for --adopt');
    same('same', file_get_contents($a['web'] . '/same.txt'));
    same(true, deployer($a)->deploy($a['src'], ['apply' => true, 'adopt' => true])['applied']);
    put($a['src'], ['same.txt' => 'again']);
    same([], deployer($a)->deploy($a['src'], ['apply' => true])['problems']);
});

test('rolled-back backups do not use up --keep', function () {
    $a = account();
    $deploy = static function (string $v) use ($a) {
        put($a['src'], ['a.txt' => $v]);
        return deployer($a)->deploy($a['src'], ['apply' => true, 'keep' => 2])['backup'];
    };
    $first = $deploy('v1');
    $deploy('v2');
    deployer($a)->rollback(['apply' => true]);
    $deploy('v3');
    same(2, count(deployer($a)->backups()));
    same($first, deployer($a)->backups()[0], 'the older usable backup is kept');
    // A used backup that holds discarded edits is never removed automatically.
    file_put_contents($a['web'] . '/a.txt', 'edit');
    $saved = deployer($a)->rollback(['apply' => true, 'discard' => true])['backup'];
    $deploy('v4');
    $deploy('v5');
    ok(in_array($saved, deployer($a)->backups(), true), 'saved edits are kept');
});

test('removes only files it created and that nobody changed', function () {
    $a = account();
    put($a['web'], ['adopted.txt' => 'before', 'same.txt' => 'same', 'foreign.txt' => 'keep']);
    put($a['src'], ['adopted.txt' => 'after', 'same.txt' => 'same', 'created.txt' => 'c', 'edited.txt' => 'e', 'keep.php' => 'k']);
    deployer($a)->deploy($a['src'], ['apply' => true, 'adopt' => true]);
    file_put_contents($a['web'] . '/edited.txt', 'edited on the server');
    foreach (['adopted.txt', 'same.txt', 'created.txt', 'edited.txt'] as $name) {
        unlink($a['src'] . "/$name");
    }
    $result = deployer($a)->deploy($a['src'], ['apply' => true]);
    same([['created.txt', 'delete']], array_map(static fn ($c) => [$c['path'], $c['action']], $result['changes']));
    same(3, count($result['notes']));
    same(['adopted.txt', 'edited.txt', 'foreign.txt', 'keep.php', 'same.txt'], array_keys(snapshot($a['web'])));
});

test('a file edited on the server stops the deploy', function () {
    $a = account();
    put($a['src'], ['index.php' => 'v1']);
    deployer($a)->deploy($a['src'], ['apply' => true]);
    file_put_contents($a['web'] . '/index.php', 'hotfix');
    put($a['src'], ['index.php' => 'v2']);
    $result = deployer($a)->deploy($a['src'], ['apply' => true]);
    ok(str_contains($result['problems'][0], '--overwrite-changed'), 'tells how');
    same('hotfix', file_get_contents($a['web'] . '/index.php'));
    deployer($a)->deploy($a['src'], ['apply' => true, 'overwriteChanged' => true]);
    same('v2', file_get_contents($a['web'] . '/index.php'));
    deployer($a)->rollback(['apply' => true]);
    same('hotfix', file_get_contents($a['web'] . '/index.php'));
});

test('dropping the cPanel PHP handler block from .htaccess stops the deploy', function () {
    $a = account();
    $block = "# php -- BEGIN cPanel-generated handler, do not edit\nAddHandler x .php\n# php -- END cPanel-generated handler\n";
    put($a['web'], ['.htaccess' => $block]);
    put($a['src'], ['.htaccess' => "Options -Indexes\n"]);
    $result = deployer($a)->deploy($a['src'], ['apply' => true, 'adopt' => true]);
    ok(str_contains($result['problems'][0], '--allow-handler-loss'), 'tells how');
    same($block, file_get_contents($a['web'] . '/.htaccess'));
    same(true, deployer($a)->deploy($a['src'], ['apply' => true, 'adopt' => true, 'allowHandlerLoss' => true])['applied']);
});

test('rollback restores replaced and removed files and removes only what was created', function () {
    $a = account();
    put($a['web'], ['wp-config.php' => 'secret', 'index.php' => 'original']);
    put($a['src'], ['index.php' => 'v1', 'old.txt' => 'old']);
    deployer($a)->deploy($a['src'], ['apply' => true, 'adopt' => true]);
    $afterFirst = snapshot($a['web']);
    unlink($a['src'] . '/old.txt');
    put($a['src'], ['index.php' => 'v2', 'new/page.txt' => 'n']);
    deployer($a)->deploy($a['src'], ['apply' => true]);

    same(false, deployer($a)->rollback()['applied']);
    ok(is_file($a['web'] . '/new/page.txt'), 'dry run changed nothing');

    deployer($a)->rollback(['apply' => true]);
    same($afterFirst, snapshot($a['web']), 'after first rollback');
    deployer($a)->rollback(['apply' => true]);
    same(['index.php' => 'original', 'wp-config.php' => 'secret'], snapshot($a['web']), 'after second rollback');
    same(0, deployer($a)->status()['managed_files']);
    refuses(static fn () => deployer($a)->rollback(['apply' => true]), '/no deploy to roll back/');
});

test('rollback does not throw away later edits without --discard-changes', function () {
    $a = account();
    put($a['src'], ['new.txt' => 'v1', 'b.txt' => 'v1']);
    deployer($a)->deploy($a['src'], ['apply' => true]);
    file_put_contents($a['web'] . '/new.txt', 'edited');
    refuses(static fn () => deployer($a)->rollback(['apply' => true]), '/--discard-changes/');
    same('edited', file_get_contents($a['web'] . '/new.txt'));
    ok(is_file($a['web'] . '/b.txt'), 'nothing was removed');
    same(false, deployer($a)->status()['unfinished_run']);
    $result = deployer($a)->rollback(['apply' => true, 'discard' => true]);
    same(['new.txt'], $result['discarded']);
    same([], snapshot($a['web']));
    same('edited', file_get_contents(deployer($a)->state . "/backups/{$result['backup']}/discarded/new.txt"));
});

test('a damaged backup stops the rollback before any change', function () {
    $a = account();
    put($a['web'], ['a.txt' => 'A', 'b.txt' => 'B']);
    put($a['src'], ['a.txt' => 'A2', 'b.txt' => 'B2']);
    $d = deployer($a);
    $id = $d->deploy($a['src'], ['apply' => true, 'adopt' => true])['backup'];
    file_put_contents($d->state . "/backups/$id/files/b.txt", 'damaged');
    refuses(static fn () => deployer($a)->rollback(['apply' => true]), '/damaged/');
    same(['a.txt' => 'A2', 'b.txt' => 'B2'], snapshot($a['web']));
});

test('a failure part way through is undone', function () {
    $a = account();
    put($a['web'], ['a.txt' => 'A', 'b.txt' => 'B']);
    put($a['src'], ['a.txt' => 'A2', 'b.txt' => 'B2', 'dir/c.txt' => 'C']);
    $d = deployer($a);
    $d->beforeChange = static function (string $path): void {
        if ($path === 'dir/c.txt') {
            throw new \RuntimeException('disk full');
        }
    };
    refuses(static fn () => $d->deploy($a['src'], ['apply' => true, 'adopt' => true]), '/undone.*disk full/');
    same(['a.txt' => 'A', 'b.txt' => 'B'], snapshot($a['web']));
    same(false, $d->status()['unfinished_run']);
    same(0, $d->status()['managed_files']);
});

test('a file that changes while deploying is not overwritten', function () {
    $a = account();
    put($a['web'], ['b.txt' => 'B']);
    put($a['src'], ['a.txt' => 'A', 'b.txt' => 'B2']);
    $d = deployer($a);
    $d->beforeChange = static function (string $path) use ($a): void {
        if ($path === 'b.txt') {
            file_put_contents($a['web'] . '/b.txt', 'someone else');
        }
    };
    refuses(static fn () => $d->deploy($a['src'], ['apply' => true, 'adopt' => true]), '/undone.*changed while/');
    // What the run had already done is undone; the other edit is kept.
    same(['b.txt' => 'someone else'], snapshot($a['web']));
    same(false, $d->status()['unfinished_run']);
});

test('a killed deploy blocks the next one until rollback', function () {
    $a = account();
    put($a['web'], ['a.txt' => 'A', 'b.txt' => 'B']);
    put($a['src'], ['a.txt' => 'A2', 'b.txt' => 'B2']);
    $script = $a['root'] . '/kill.php';
    file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 2) . '/php/src/deploy.php', true) . ';
        $d = new CpanelKit\Deployer(["home" => $argv[1], "target" => "public_html"]);
        $d->beforeChange = function ($p) { if ($p === "b.txt") { exit(9); } };
        $d->deploy($argv[2], ["apply" => true, "adopt" => true]);');
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($a['home']) . ' ' . escapeshellarg($a['src']), $out, $code);
    same(9, $code);
    same('A2', file_get_contents($a['web'] . '/a.txt'), 'half applied');
    ok(deployer($a)->status()['unfinished_run'], 'unfinished run is recorded');
    refuses(static fn () => deployer($a)->deploy($a['src'], ['apply' => true]), '/rollback/');
    // A temporary file left behind by the kill is cleaned up.
    $id = deployer($a)->status()['rollback_would_undo'];
    put($a['web'], [".cpk-tmp-$id-dead" => 'partial']);
    deployer($a)->rollback(['apply' => true]);
    same(['a.txt' => 'A', 'b.txt' => 'B'], snapshot($a['web']));
    same(false, deployer($a)->status()['unfinished_run']);
});

test('only one run at a time', function () {
    $a = account();
    put($a['src'], ['a.txt' => 'A']);
    $d = deployer($a);
    mkdir($d->state, 0700, true);
    $handle = fopen($d->state . '/lock', 'c');
    ok(flock($handle, LOCK_EX | LOCK_NB), 'test holds the lock');
    refuses(static fn () => $d->deploy($a['src'], ['apply' => true]), '/running/');
    refuses(static fn () => $d->rollback(['apply' => true]), '/running/');
    fclose($handle);
    same([], snapshot($a['web']));
});

test('keeps only the newest backups', function () {
    $a = account();
    foreach (range(1, 4) as $n) {
        put($a['src'], ['a.txt' => "v$n"]);
        deployer($a)->deploy($a['src'], ['apply' => true, 'keep' => 2]);
    }
    $backups = deployer($a)->backups();
    same(2, count($backups));
    ok(str_starts_with($backups[0], '000003-'), 'oldest kept is number 3');
    deployer($a)->rollback(['apply' => true]);
    deployer($a)->rollback(['apply' => true]);
    same('v2', file_get_contents($a['web'] . '/a.txt'));
    refuses(static fn () => deployer($a)->rollback(['apply' => true]), '/not available/');
});

test('refuses dangerous targets', function () {
    $a = account();
    foreach (['.ssh', 'mail', 'etc', '.cpanel', 'public_html/.git'] as $dir) {
        mkdir($a['home'] . "/$dir", 0755, true);
    }
    $try = static fn (string $target) => static fn () => new Deployer(['home' => $a['home'], 'target' => $target]);
    refuses($try('.'), '/must not contain/');
    refuses($try(''), '/empty/');
    refuses($try($a['home']), '/not the home folder/');
    refuses($try('public_html/../..'), '/must not contain/');
    refuses($try($a['root']), '/inside the home/');
    refuses($try($a['root'] . '/src'), '/inside the home/');
    refuses($try('.ssh'), '/system folder/');
    refuses($try('mail'), '/system folder/');
    refuses($try('etc'), '/system folder/');
    refuses($try('.cpanel'), '/system folder/');
    refuses($try('public_html/.git'), '/system folder/');
    refuses($try('nothing-here'), '/does not exist/');
    refuses(static fn () => new Deployer(['home' => '/', 'target' => 'x']), '/home folder|Refusing/');
    refuses(static fn () => new Deployer(['home' => '', 'target' => 'x']), '/--home/');
});

test('refuses a target that is a link or goes through one', function () {
    $a = account();
    $outside = tempDir();
    mkdir("$outside/sub");
    linkDir($outside, $a['home'] . '/linked');
    linkDir($a['web'], $a['home'] . '/www');
    foreach (['linked', 'linked/sub', 'www'] as $target) {
        refuses(static fn () => new Deployer(['home' => $a['home'], 'target' => $target]), '/link/');
    }
});

test('never writes through a link inside the target', function () {
    $a = account();
    $outside = tempDir();
    put($outside, ['x.txt' => 'untouched']);
    linkDir($outside, $a['web'] . '/assets');
    put($a['src'], ['assets/x.txt' => 'attack', 'index.php' => 'i']);
    $result = deployer($a)->deploy($a['src'], ['apply' => true, 'adopt' => true]);
    same(false, $result['applied']);
    same('untouched', file_get_contents("$outside/x.txt"));
    ok(!is_file($a['web'] . '/index.php'), 'nothing at all was written');
});

test('does not remove through a link that replaced a deployed folder', function () {
    $a = account();
    $outside = tempDir();
    put($a['src'], ['d/x.txt' => 'same', 'index.php' => 'i']);
    deployer($a)->deploy($a['src'], ['apply' => true]);
    \CpanelKit\removeTree($a['web'] . '/d');
    put($outside, ['x.txt' => 'same']);
    linkDir($outside, $a['web'] . '/d');
    unlink($a['src'] . '/d/x.txt');
    deployer($a)->deploy($a['src'], ['apply' => true]);
    same('same', file_get_contents("$outside/x.txt"));
});

test('refuses links in the source', function () {
    $a = account();
    $outside = tempDir();
    put($outside, ['secret' => 's']);
    linkDir($outside, $a['src'] . '/leak');
    refuses(static fn () => deployer($a)->deploy($a['src']), '/link/');
});

test('refuses overlapping source, target and state folders and an empty source', function () {
    $a = account();
    refuses(static fn () => deployer($a)->deploy($a['src']), '/no files/');
    refuses(static fn () => deployer($a)->deploy($a['web']), '/source and the target/');
    refuses(static fn () => deployer($a)->deploy($a['home']), '/source and the target/');
    refuses(static fn () => deployer($a, ['state' => $a['web'] . '/state']), '/state folder and the target/');
    refuses(static fn () => deployer($a, ['state' => $a['home'] . '/public_html/../s']), '/must not contain/');
    mkdir($a['home'] . '/site');
    refuses(static fn () => new Deployer(['home' => $a['home'], 'target' => 'site', 'state' => $a['web'] . '/state']), '/web folder/');
});

test('command line: dry run by default, exit codes and JSON', function () {
    $a = account();
    put($a['src'], ['index.php' => 'x']);
    $run = static function (array $args): array {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/php/cpanel-kit.php');
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        exec("$command 2>&1", $out, $code);
        return [$code, implode("\n", $out)];
    };
    $base = ['--home', $a['home'], '--target', 'public_html'];
    [$code, $out] = $run(['deploy', '--source', $a['src'], ...$base]);
    same(0, $code, $out);
    ok(str_contains($out, 'Dry run'), 'says it is a dry run');
    same([], snapshot($a['web']));
    [$code, $out] = $run(['deploy', '--source', $a['src'], '--apply', '--json', ...$base]);
    same(0, $code, $out);
    same(true, json_decode($out, true)['applied']);
    same(0, $run(['status', ...$base])[0]);
    [$code, $out] = $run(['rollback', '--apply', ...$base]);
    same(0, $code, $out);
    same([], snapshot($a['web']));
    same(1, $run(['rollback', ...$base])[0]);
    $run(['deploy', '--source', $a['src'], '--apply', ...$base]);
    [$code, $out] = $run(['rollback', '--apply', '--backup', 'something-else', ...$base]);
    same(1, $code, $out);
    ok(str_contains($out, 'in between'), 'names the reason');
    same(['index.php' => 'x'], snapshot($a['web']));
    same(2, $run(['deploy', ...$base])[0]);
    same(2, $run(['deploy', '--source'])[0]);
    same(2, $run(['deploy', '--force', ...$base])[0]);
    same(2, $run(['destroy'])[0]);
    same(2, $run([])[0]);
    same(0, $run(['--help'])[0]);
});

test('a failed backup leaves no half-written folder behind', function () {
    $a = account();
    put($a['src'], ['a.txt' => 'v1']);
    deployer($a)->deploy($a['src'], ['apply' => true]);
    put($a['src'], ['a.txt' => 'v2']);
    $d = deployer($a);
    $d->beforeBackupCopy = static function (): void {
        throw new \RuntimeException('disk full while copying');
    };
    try {
        $d->deploy($a['src'], ['apply' => true]);
        throw new \RuntimeException('expected a failure');
    } catch (\RuntimeException $error) {
        ok(str_contains($error->getMessage(), 'disk full'), 'the failure is reported');
    }
    same(1, count(\CpanelKit\listNames($d->state . '/backups')), 'only the first backup folder exists');
    same(1, count($d->backups()));
    same('v1', file_get_contents($a['web'] . '/a.txt'));
    same(false, $d->status()['unfinished_run']);
});

test('half-written backups do not count towards --keep and are cleaned up', function () {
    $a = account();
    foreach (['v1', 'v2'] as $n) {
        put($a['src'], ['a.txt' => $n]);
        deployer($a)->deploy($a['src'], ['apply' => true, 'keep' => 2]);
    }
    $d = deployer($a);
    $good = $d->backups();
    same(2, count($good));
    // What a killed run leaves: a folder with a valid name, copies, and no backup.json.
    foreach (['000050-20300101T000000Z-aaaaaaaa', '000051-20300101T000000Z-bbbbbbbb'] as $orphan) {
        mkdir($d->state . "/backups/$orphan/files", 0700, true);
        file_put_contents($d->state . "/backups/$orphan/files/a.txt", 'half');
    }
    same($good, $d->backups(), 'orphans are not listed as backups');
    same($good, $d->status()['backups']);
    put($a['src'], ['a.txt' => 'v3']);
    deployer($a)->deploy($a['src'], ['apply' => true, 'keep' => 2]);
    $names = \CpanelKit\listNames($d->state . '/backups');
    same(2, count($names), 'orphans are gone and the two newest real backups stay');
    same($good[1], $names[0], 'the older good backup was not pushed out by orphans');
    ok(!in_array('000051-20300101T000000Z-bbbbbbbb', $names, true), 'orphan removed');
    deployer($a)->rollback(['apply' => true]);
    same('v2', file_get_contents($a['web'] . '/a.txt'));
});

test('two state folders cannot work on the same target at once', function () {
    $a = account();
    put($a['src'], ['a.txt' => 'A']);
    $first = deployer($a, ['state' => $a['root'] . '/state-one']);
    $second = deployer($a, ['state' => $a['root'] . '/state-two']);
    $seen = [];
    $first->beforeChange = static function () use ($second, $a, &$seen): void {
        foreach (['deploy', 'rollback'] as $kind) {
            try {
                $kind === 'deploy' ? $second->deploy($a['src'], ['apply' => true]) : $second->rollback(['apply' => true]);
                $seen[$kind] = 'ran';
            } catch (\CpanelKit\Refused $error) {
                $seen[$kind] = $error->getMessage();
            }
        }
    };
    $first->deploy($a['src'], ['apply' => true]);
    foreach (['deploy', 'rollback'] as $kind) {
        ok(isset($seen[$kind]) && str_contains($seen[$kind], 'running'), "$kind is refused while the target is in use");
    }
    same(['a.txt' => 'A'], snapshot($a['web']));
    // The lock is released afterwards.
    same(true, $second->deploy($a['src'], ['apply' => true, 'adopt' => true])['applied']);
});

test('removing a deployed .htaccess that holds the cPanel handler block is refused', function () {
    $a = account();
    $block = "# php -- BEGIN cPanel-generated handler, do not edit\nAddHandler x .php\n# php -- END cPanel-generated handler\n";
    put($a['src'], ['.htaccess' => $block, 'index.php' => 'x']);
    deployer($a)->deploy($a['src'], ['apply' => true]);
    unlink($a['src'] . '/.htaccess');
    $result = deployer($a)->deploy($a['src'], ['apply' => true]);
    same(false, $result['applied']);
    ok(str_contains($result['problems'][0], '--allow-handler-loss'), 'tells how');
    same($block, file_get_contents($a['web'] . '/.htaccess'));
    $result = deployer($a)->deploy($a['src'], ['apply' => true, 'allowHandlerLoss' => true]);
    same(true, $result['applied']);
    same(['index.php' => 'x'], snapshot($a['web']));
    // A deployed .htaccess without the block can be removed as before.
    put($a['src'], ['.htaccess' => "Options -Indexes\n"]);
    deployer($a)->deploy($a['src'], ['apply' => true]);
    unlink($a['src'] . '/.htaccess');
    same(true, deployer($a)->deploy($a['src'], ['apply' => true])['applied']);
    same(['index.php' => 'x'], snapshot($a['web']));
});

test('a state folder that holds other things is refused', function () {
    $a = account();
    $other = $a['root'] . '/documents';
    put($other, ['thesis.docx' => 'precious', 'backups/old.txt' => 'also precious']);
    unlink($other . '/backups/old.txt');
    rmdir($other . '/backups');
    $try = static fn () => deployer($a, ['state' => $other]);
    refuses($try, '/not empty and has no files of this tool/');
    refuses(static fn () => deployer($a, ['state' => $other])->status(), '/not empty/');
    same(['thesis.docx' => 'precious'], snapshot($other));
    // An empty folder, a new one, and one this tool made are all fine.
    $empty = $a['root'] . '/empty';
    mkdir($empty);
    put($a['src'], ['a.txt' => 'A']);
    same(true, deployer($a, ['state' => $empty])->deploy($a['src'], ['apply' => true])['applied']);
    same(true, deployer($a, ['state' => $empty])->deploy($a['src'], ['apply' => true])['applied']);
    same(true, deployer($a, ['state' => $a['root'] . '/fresh'])->deploy($a['src'], ['apply' => true, 'adopt' => true])['applied']);
});

test('more system folders and every top-level dot folder are refused as a target', function () {
    $a = account();
    $names = ['.config', '.cache', '.local', '.npm', '.composer', '.cphulk', '.spamassassin', 'public_ftp',
        'Maildir', 'lscache', '.mystery-tool', '.well-known', 'access-logs', 'perl5', '.letsencrypt'];
    foreach ($names as $name) {
        mkdir($a['home'] . "/$name", 0755, true);
        refuses(static fn () => new Deployer(['home' => $a['home'], 'target' => $name]), '/system folder/');
    }
    same(true, (new Deployer(['home' => $a['home'], 'target' => 'public_html']))->target !== '');
});

test('--json output stays small for a very large plan and still tells the real counts', function () {
    $a = account();
    for ($i = 0; $i < 2100; $i++) {
        put($a['src'], [sprintf('d%02d/file-%04d.txt', $i % 30, $i) => "x$i"]);
    }
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../php/cpanel-kit.php')
        . ' deploy --json --source ' . escapeshellarg($a['src']) . ' --home ' . escapeshellarg($a['home']) . ' --target public_html 2>&1';
    exec($command, $out, $code);
    same(0, $code);
    $text = implode("\n", $out);
    $json = json_decode($text, true);
    ok(is_array($json), 'valid JSON: ' . substr($text, 0, 200));
    same(2000, count($json['changes']));
    same(2100, $json['changes_total']);
    same(true, $json['truncated']);
    same(false, $json['applied']);
    ok(strlen($text) < 400000, 'the output is small: ' . strlen($text));
    same([], snapshot($a['web']));
});

test('the command line script does nothing when a web server runs it', function () {
    $script = dirname(__DIR__, 2) . '/php/cpanel-kit.php';
    $source = (string) file_get_contents($script);
    $guard = strpos($source, "if (PHP_SAPI !== 'cli')");
    ok($guard !== false && $guard < strpos($source, 'require '), 'the PHP_SAPI check comes before anything is loaded');
    $cgi = dirname(PHP_BINARY) . '/php-cgi' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    if (!is_file($cgi)) {
        return; // php-cgi is not installed here; the text check above still runs
    }
    $env = getenv() + ['REDIRECT_STATUS' => '1', 'REQUEST_METHOD' => 'GET', 'GATEWAY_INTERFACE' => 'CGI/1.1',
        'QUERY_STRING' => '--help', 'SCRIPT_FILENAME' => $script];
    $process = proc_open([$cgi, '-d', 'register_argc_argv=1'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    ok(is_resource($process), 'php-cgi starts');
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);
    ok(str_contains($out, 'Status: 404'), "answers 404: $out");
    ok(!str_contains($out, 'cpanel-kit:'), 'prints no help or output of the tool');
});

test('--keep takes only a whole number from 1 to 999, and --version matches package.json', function () {
    $a = account();
    put($a['src'], ['index.php' => 'x']);
    $run = static function (array $args): array {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/php/cpanel-kit.php');
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        exec("$command 2>&1", $out, $code);
        return [$code, implode("\n", $out)];
    };
    $base = ['deploy', '--source', $a['src'], '--home', $a['home'], '--target', 'public_html'];
    foreach (['2.9', '0.5', '0', '1000', '1e2', '-1', ' 3'] as $keep) {
        [$code, $out] = $run([...$base, '--keep', $keep]);
        same(2, $code, "--keep '$keep': $out");
        ok(str_contains($out, '--keep must be a whole number from 1 to 999'), "message for '$keep': $out");
    }
    same(0, $run([...$base, '--keep', '3'])[0]);
    same(0, $run([...$base, '--keep=999'])[0]);

    $package = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/package.json'), true);
    foreach ([['--version'], ['status', '--version'], ['deploy', '--version', '--target', 'x']] as $args) {
        [$code, $out] = $run($args);
        same(0, $code, implode(' ', $args) . ": $out");
        same($package['version'], $out, implode(' ', $args));
    }
});
