<?php

declare(strict_types=1);

namespace CpanelKit\Tests;

use CpanelKit\Drill;

const NAME = 'backup-12.10.2026_01-02-03_demo.tar.gz';

/** Entries of a small, healthy full backup. */
function goodEntries(): array
{
    $top = 'backup-12.10.2026_01-02-03_demo';
    return [
        tarEntry("$top/", '', '5'),
        tarEntry("$top/homedir/", '', '5'),
        tarEntry("$top/homedir/public_html/index.php", '<?php echo 1;'),
        tarEntry("$top/homedir/mail/new/1700000000.M1P2.host,S=3:2,S", 'abc'),
        tarEntry("$top/mysql/demo_wp.sql", "CREATE TABLE t (id int);\n-- Dump completed on 2026-12-10\n"),
        tarEntry("$top/mysql.sql", 'GRANT x;'),
    ];
}

function statuses(array $result): array
{
    return array_column($result['checks'], 'status', 'check');
}

function drill(string $archive, array $options = []): array
{
    $options['workdir'] ??= tempDir();
    return (new Drill())->run($archive, $options);
}

test('drill passes a healthy backup and removes what it unpacked', function () {
    $dir = tempDir();
    $work = tempDir();
    $result = drill(tarFile("$dir/" . NAME, goodEntries()), ['workdir' => $work]);
    same(true, $result['passed'], json_encode($result['checks']));
    same([['demo_wp', 'complete']], array_map(static fn ($d) => [$d['name'], $d['dump']], $result['databases']));
    same([], snapshot($work), 'work folder is empty again');
    ok(!str_contains(json_encode($result), '<?php'), 'no file content in the report');
});

test('drill --keep-files leaves the unpacked copy', function () {
    $dir = tempDir();
    $result = drill(tarFile("$dir/" . NAME, goodEntries()), ['keep' => true]);
    ok(is_file($result['unpacked_to'] . '/backup-12.10.2026_01-02-03_demo/homedir/public_html/index.php'), 'unpacked');
});

test('drill reads homedir.tar inside the backup and a plain .tar', function () {
    $dir = tempDir();
    tarFile("$dir/inner.tar", [tarEntry('./public_html/index.html', 'hi')], false);
    $result = drill(tarFile("$dir/outer.tar", [tarEntry('b/homedir.tar', file_get_contents("$dir/inner.tar"))], false));
    same('pass', statuses($result)['homedir.tar']);
    same('pass', statuses($result)['web files']);
});

test('drill fails a cut or damaged archive', function () {
    $dir = tempDir();
    tarFile("$dir/good.tar.gz", goodEntries());
    $data = file_get_contents("$dir/good.tar.gz");
    $cases = [
        'half' => substr($data, 0, intdiv(strlen($data), 2)),
        'no-trailer' => substr($data, 0, -4),
        'bad-checksum' => substr($data, 0, -8) . "\0\0\0\0" . substr($data, -4),
        'cut-tar' => substr(gzdecode($data), 0, 1500),
        'not-an-archive' => str_repeat('hello ', 200),
        'empty' => '',
    ];
    foreach ($cases as $name => $content) {
        file_put_contents("$dir/$name.tar.gz", $content);
        $result = drill("$dir/$name.tar.gz");
        same(false, $result['passed'], $name);
        same('fail', statuses($result)['archive'], $name);
    }
});

test('drill never writes outside its own folder and creates no links', function () {
    $dir = tempDir();
    $work = tempDir();
    $archive = tarFile("$dir/evil.tar.gz", [
        tarEntry('b/homedir/public_html/ok.txt', 'ok'),
        tarEntry('../escape1.txt', 'x'),
        tarEntry('b/../../escape2.txt', 'x'),
        tarEntry("$dir/escape3.txt", 'x'),
        tarEntry('b/homedir/link', '', '2', '/etc'),
        tarEntry('b/homedir/link/passwd', 'through the link'),
        tarEntry('b/homedir/hard', '', '1', '../../x'),
        tarEntry('b/homedir/dev', '', '3'),
    ]);
    $result = drill($archive, ['workdir' => $work, 'keep' => true]);
    same(false, $result['passed']);
    same('fail', statuses($result)['paths']);
    ok(!is_file("$work/escape1.txt") && !is_file("$work/escape2.txt") && !is_file("$dir/escape3.txt"), 'no escape');
    $unpacked = $result['unpacked_to'] . '/b/homedir';
    ok(!is_link("$unpacked/link") && is_dir("$unpacked/link"), 'the link was not created');
    ok(!file_exists("$unpacked/hard") && !file_exists("$unpacked/dev"), 'no hard link or device');
});

test('drill makes names safe for Windows and keeps duplicates', function () {
    same('a/b_c/_con.txt/d', Drill::safeName('./a/b:c/con.txt/d. ', true));
    same('a/b:c', Drill::safeName('a/b:c', false));
    same(null, Drill::safeName('/etc/passwd', false));
    same(null, Drill::safeName('a/../b', true));
    $dir = tempDir();
    $result = drill(tarFile("$dir/d.tar.gz", [tarEntry('homedir/a', '1'), tarEntry('homedir/a', '2')]), ['keep' => true]);
    same('2', file_get_contents($result['unpacked_to'] . '/homedir/a~1'));
});

test('drill reads long names', function () {
    $dir = tempDir();
    $long = 'homedir/public_html/' . str_repeat('a', 120) . '.txt';
    $result = drill(tarFile("$dir/l.tar.gz", [tarEntry('././@LongLink', "$long\0", 'L'), tarEntry(substr($long, 0, 99), 'x')]), [
        'require' => [$long],
    ]);
    same('pass', statuses($result)['required'], json_encode($result['checks']));
});

test('drill reports cut or unmarked database dumps and missing files', function () {
    $dir = tempDir();
    $cut = tarFile("$dir/a.tar.gz", [tarEntry('homedir/public_html/i', 'i'), tarEntry('mysql/db.sql', "CREATE TABLE t (id int);\nINSERT INTO t VAL")]);
    same('fail', statuses(drill($cut))['databases']);
    $unmarked = tarFile("$dir/b.tar.gz", [tarEntry('homedir/public_html/i', 'i'), tarEntry('mysql/db.sql', "INSERT INTO t VALUES (1);\n")]);
    $result = drill($unmarked);
    same('fail', statuses($result)['databases']);
    same(false, $result['passed']);
    $allowed = drill($unmarked, ['allowUnmarkedDumps' => true]);
    same('warn', statuses($allowed)['databases']);
    same(true, $allowed['passed']);
    same(false, drill($unmarked, ['allowUnmarkedDumps' => true, 'strict' => true])['passed']);
    $missing = drill($unmarked, ['require' => ['homedir/public_html/wp-config.php']]);
    same('fail', statuses($missing)['required']);
});

test('drill fails an archive that is not an account backup', function () {
    $dir = tempDir();
    $result = drill(tarFile("$dir/x.tar.gz", [tarEntry('photos/a.jpg', 'x')]));
    same('fail', statuses($result)['home folder']);
});

test('drill checks the age written in the file name', function () {
    $dir = tempDir();
    $archive = tarFile("$dir/" . NAME, goodEntries());
    $now = Drill::timeFromName(NAME) + 3 * 86400;
    same('pass', statuses(drill($archive, ['maxAgeDays' => 4.0, 'now' => $now]))['age']);
    same('fail', statuses(drill($archive, ['maxAgeDays' => 2.0, 'now' => $now]))['age']);
    copy($archive, "$dir/copy.tar.gz");
    same('fail', statuses(drill("$dir/copy.tar.gz", ['maxAgeDays' => 9.0]))['age']);
});

test('drill stops at the size limit and refuses a work folder inside a web folder', function () {
    $dir = tempDir();
    $archive = tarFile("$dir/big.tar.gz", [tarEntry('homedir/big', str_repeat('a', 5000))]);
    $work = tempDir();
    $result = (new Drill(1000))->run($archive, ['workdir' => $work]);
    same('fail', statuses($result)['archive']);
    same([], snapshot($work));
    mkdir("$work/public_html");
    refuses(static fn () => drill($archive, ['workdir' => "$work/public_html"]), '/web folder/');
    refuses(static fn () => drill("$dir/none.tar.gz"), '/not found/');
    refuses(static fn () => drill($archive, ['require' => ['../x']]), '/must not contain/');
});

test('drill reads an archive made by the system tar program', function () {
    $dir = tempDir();
    put("$dir/backup-x", [
        'homedir/public_html/index.php' => 'x',
        'homedir/public_html/' . str_repeat('n', 150) . '.txt' => 'long',
        'mysql/db.sql' => "-- Dump completed\n",
    ]);
    // Relative names stop GNU tar from reading "C:" as a remote host.
    $old = getcwd();
    chdir($dir);
    exec('tar -czf made.tar.gz backup-x 2>&1', $out, $code);
    chdir($old);
    same(0, $code, implode(' ', $out));
    $result = drill("$dir/made.tar.gz", ['require' => ['homedir/public_html/' . str_repeat('n', 150) . '.txt']]);
    same(true, $result['passed'], json_encode($result['checks']));
});

test('drill fails a dump cut at a statement end, an empty dump and an empty website by default', function () {
    $dir = tempDir();
    $web = tarEntry('homedir/public_html/i', 'i');
    // Cut after a complete INSERT: it ends with ";" but has no end marker.
    $cutClean = tarFile("$dir/a.tar.gz", [$web, tarEntry('mysql/db.sql', "CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n")]);
    $result = drill($cutClean);
    same(false, $result['passed'], json_encode($result['checks']));
    same('fail', statuses($result)['databases']);
    $zero = tarFile("$dir/b.tar.gz", [$web, tarEntry('mysql/db.sql', '')]);
    same(false, drill($zero)['passed']);
    same(false, drill($zero, ['allowUnmarkedDumps' => true])['passed'], 'a zero-byte dump never passes');
    $noWeb = tarFile("$dir/c.tar.gz", [tarEntry('homedir/.bashrc', 'x'), tarEntry('mysql/db.sql', "-- Dump completed\n")]);
    $result = drill($noWeb);
    same('fail', statuses($result)['web files']);
    same(false, $result['passed']);
    $allowed = drill($noWeb, ['allowEmptyWeb' => true]);
    same('warn', statuses($allowed)['web files']);
    same(true, $allowed['passed']);
    same(false, drill($noWeb, ['allowEmptyWeb' => true, 'strict' => true])['passed']);
});

test('drill fails a required file that is empty', function () {
    $dir = tempDir();
    $archive = tarFile("$dir/a.tar.gz", [
        tarEntry('homedir/public_html/i', 'i'), tarEntry('homedir/public_html/wp-config.php', ''),
        tarEntry('homedir/public_html/ok.php', 'x'), tarEntry('homedir/empty/', '', '5'),
        tarEntry('mysql/db.sql', "-- Dump completed\n"),
    ]);
    $result = drill($archive, ['require' => ['homedir/public_html/wp-config.php']]);
    same('fail', statuses($result)['required']);
    ok(str_contains(json_encode($result['checks']), 'is present but empty'), 'says why');
    same(false, $result['passed']);
    same('pass', statuses(drill($archive, ['require' => ['homedir/public_html/ok.php']]))['required']);
    same('fail', statuses(drill($archive, ['require' => ['homedir/empty']]))['required']);
});

test('drill fails an extended header with a size that is not plain digits', function () {
    $dir = tempDir();
    foreach (['-1', '1e3', '12abc'] as $bad) {
        $record = " size=$bad\n";
        $record = (strlen($record) + 2) . $record;
        $entries = goodEntries();
        array_splice($entries, 2, 0, [tarEntry('PaxHeaders/x', $record, 'x')]);
        $result = drill(tarFile("$dir/pax.tar.gz", $entries));
        same('fail', statuses($result)['archive'], "size=$bad");
        ok(str_contains($result['checks'][0]['detail'], 'invalid size'), "message for size=$bad: {$result['checks'][0]['detail']}");
    }
    $record = " size=13\n";
    $entries = goodEntries();
    array_splice($entries, 2, 0, [tarEntry('PaxHeaders/x', (strlen($record) + 2) . $record, 'x')]);
    same(true, drill(tarFile("$dir/ok.tar.gz", $entries))['passed'], 'a plain pax size still works');
});

test('drill refuses a --max-gb that does not fit in an integer', function () {
    $dir = tempDir();
    $archive = tarFile("$dir/" . NAME, goodEntries());
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/php/cpanel-kit.php')
        . ' drill ' . escapeshellarg($archive) . ' --workdir ' . escapeshellarg($dir);
    exec("$command --max-gb 10000000000 2>&1", $out, $code);
    same(2, $code, 'exit code: ' . implode(' ', $out));
    ok(str_contains(implode("\n", $out), 'at most'), implode(' ', $out));
    exec("$command --max-gb 1000000 2>&1", $out2, $code2);
    same(0, $code2, 'the largest allowed value works: ' . implode(' ', $out2));
});

test('removing a folder never changes the mode of a file that a link inside points to', function () {
    $dir = tempDir();
    put($dir, ['outside.txt' => 'keep', 'tree/inner.txt' => 'x']);
    chmod("$dir/outside.txt", 0644);
    if (!@symlink("$dir/outside.txt", "$dir/tree/link")) {
        return; // This system cannot make file links without special rights.
    }
    \CpanelKit\removeTree("$dir/tree");
    clearstatcache();
    ok(!file_exists("$dir/tree"), 'the folder is gone');
    same('keep', file_get_contents("$dir/outside.txt"), 'content of the linked file');
    if (PHP_OS_FAMILY !== 'Windows') { // Windows keeps only a read-only flag, so file modes cannot be compared there.
        same(0644, fileperms("$dir/outside.txt") & 0777, 'mode of the linked file');
    }
});

test('drill fails a backup whose file name has a date in the future', function () {
    $dir = tempDir();
    $archive = tarFile("$dir/" . NAME, goodEntries());
    $made = Drill::timeFromName(NAME);
    $result = drill($archive, ['maxAgeDays' => 7.0, 'now' => $made - 2 * 86400]);
    same('fail', statuses($result)['age']);
    $age = array_values(array_filter($result['checks'], static fn ($c) => $c['check'] === 'age'))[0];
    ok(str_contains($age['detail'], 'The date in the file name is in the future'), $age['detail']);
    // Less than a day ahead is allowed: the server clock and the time zone of the name may differ.
    same('pass', statuses(drill($archive, ['maxAgeDays' => 7.0, 'now' => $made - 3600]))['age']);
});
