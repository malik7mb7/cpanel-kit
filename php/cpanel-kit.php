<?php

declare(strict_types=1);

namespace CpanelKit;

// This file is a command line tool. If a web server ever runs it, do nothing.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/src/deploy.php';
require __DIR__ . '/src/drill.php';

/** Also in package.json; a test checks that both say the same. */
const VERSION = '0.1.0';

const HELP = <<<'TXT'
cpanel-kit: safe deploy, rollback and restore drill for cPanel hosting.

  php cpanel-kit.php deploy   --source DIR --target DIR [--apply]
  php cpanel-kit.php rollback --target DIR [--apply]
  php cpanel-kit.php status   --target DIR
  php cpanel-kit.php drill    BACKUP.tar.gz
  php cpanel-kit.php --version

deploy, rollback and status:
  --target DIR          folder to deploy into, absolute or relative to home
  --home DIR            home folder of the account (default: $HOME)
  --state-dir DIR       where backups are kept (default: ~/.cpanel-kit/...)
  --apply               make the changes (without it nothing is changed)
  --json                print JSON

deploy:
  --source DIR          folder with the new files
  --exclude PATTERN     do not deploy matching names or paths (repeatable)
  --adopt               replace files that this tool did not deploy
  --overwrite-changed   replace files that were edited on the server
  --allow-handler-loss  allow dropping cPanel's PHP block from .htaccess
  --keep N              backups to keep, 1 to 999 (default 5)
  --label TEXT          note stored with the deploy, such as a commit id

rollback:
  --discard-changes     also replace files edited after the deploy
  --backup ID           only roll back if this is the last backup

drill:
  --workdir DIR         where to unpack (default: the system temp folder)
  --require PATH        a path that must be in the backup (repeatable)
  --max-age-days N      fail if the backup is older
  --max-gb N            unpack size limit (default 20)
  --strict              treat warnings as failures
  --allow-empty-web     do not fail when homedir/public_html has no files
  --allow-unmarked-dumps  do not fail a dump that lacks the "Dump completed" line
  --keep-files          keep the unpacked folder
  --json                print JSON

Exit code: 0 success, 1 refused or failed, 2 wrong usage.
TXT;

/** @return array{0:?string, 1:list<string>, 2:array<string, mixed>} */
function parseArgs(array $argv): array
{
    $flags = ['apply', 'json', 'adopt', 'overwrite-changed', 'allow-handler-loss', 'discard-changes', 'strict', 'keep-files', 'allow-empty-web', 'allow-unmarked-dumps', 'help', 'version'];
    $values = ['target', 'source', 'home', 'state-dir', 'keep', 'label', 'backup', 'workdir', 'max-age-days', 'max-gb'];
    $lists = ['exclude', 'require'];
    $options = [];
    $words = [];
    for ($i = 0; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if (!str_starts_with($arg, '--')) {
            $words[] = $arg;
            continue;
        }
        [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
        if (in_array($name, $flags, true) && $value === null) {
            $options[$name] = true;
            continue;
        }
        if (!in_array($name, $values, true) && !in_array($name, $lists, true)) {
            throw new \InvalidArgumentException("Unknown option: $arg");
        }
        if ($value === null) {
            $value = $argv[++$i] ?? null;
            if ($value === null || str_starts_with($value, '--')) {
                throw new \InvalidArgumentException("Missing value for --$name");
            }
        }
        if (in_array($name, $lists, true)) {
            $options[$name][] = $value;
        } else {
            $options[$name] = $value;
        }
    }
    $command = array_shift($words);
    return [$command, $words, $options];
}

function positive(array $options, string $name): ?float
{
    if (!isset($options[$name])) {
        return null;
    }
    if (!is_numeric($options[$name]) || (float) $options[$name] <= 0) {
        throw new \InvalidArgumentException("--$name must be a number above 0");
    }
    return (float) $options[$name];
}

/** The most entries of one list that --json prints, so the output stays small for huge deploys. */
const JSON_LIST_LIMIT = 2000;

/**
 * The --json form of a result: lists are cut after JSON_LIST_LIMIT entries and
 * "<name>_total" tells the real count. Small fields such as "applied", "backup"
 * and "problems_total" are never cut.
 */
function jsonForm(array $result): array
{
    unset($result['tracked']);
    if (isset($result['changes'])) {
        $result['changes'] = array_map(static fn ($c) => ['path' => $c['path'], 'action' => $c['action']], $result['changes']);
    }
    foreach (['changes', 'restored', 'removed', 'discarded', 'notes', 'problems', 'backups', 'checks'] as $key) {
        if (isset($result[$key]) && is_array($result[$key])) {
            $total = count($result[$key]);
            $result["{$key}_total"] = $total;
            if ($total > JSON_LIST_LIMIT) {
                $result[$key] = array_slice($result[$key], 0, JSON_LIST_LIMIT);
                $result['truncated'] = true;
            }
        }
    }
    return $result;
}

function show(array $result, bool $json, string $command): void
{
    if ($json) {
        echo json_encode(jsonForm($result), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        return;
    }
    if ($command === 'deploy') {
        echo "Target: {$result['target']}\n";
        foreach ($result['changes'] as $change) {
            printf("  %-7s %s\n", $change['action'], $change['path']);
        }
        $counts = array_count_values(array_column($result['changes'], 'action'));
        printf("%d to create, %d to update, %d to remove, %d unchanged.\n",
            $counts['create'] ?? 0, $counts['update'] ?? 0, $counts['delete'] ?? 0, $result['unchanged']);
        foreach ($result['notes'] as $note) {
            echo "Note: $note\n";
        }
        foreach ($result['problems'] as $problem) {
            echo "Stop: $problem\n";
        }
        if ($result['problems'] !== []) {
            echo "Nothing was changed.\n";
        } elseif (!$result['applied']) {
            echo "Dry run: nothing was changed. Add --apply to deploy.\n";
        } else {
            echo $result['backup'] === null ? "Done. No files needed to change.\n" : "Done. Backup: {$result['backup']}\n";
        }
        return;
    }
    if ($command === 'rollback') {
        foreach (['restored' => 'restore', 'removed' => 'remove'] as $key => $verb) {
            foreach ($result[$key] as $path) {
                printf("  %-7s %s\n", $verb, $path);
            }
        }
        foreach ($result['discarded'] as $path) {
            echo "Note: $path was changed after the deploy"
                . ($result['applied'] ? ' (a copy was saved).' : ', so --discard-changes would be needed.') . "\n";
        }
        echo $result['applied']
            ? "Rolled back using backup {$result['backup']}.\n"
            : "Dry run for backup {$result['backup']}: nothing was changed. Add --apply to roll back.\n";
        return;
    }
    if ($command === 'status') {
        echo "Target:        {$result['target']}\n";
        echo "State folder:  {$result['state']}\n";
        echo "Managed files: {$result['managed_files']}\n";
        echo 'Last deploy:   ' . ($result['deployed_at'] ?? 'none') . ($result['label'] ? " ({$result['label']})" : '') . "\n";
        echo 'Backups:       ' . count($result['backups']) . "\n";
        if ($result['unfinished_run']) {
            echo "The last run did not finish. Run rollback.\n";
        }
        return;
    }
    echo "Restore drill: {$result['archive']}\n";
    foreach ($result['checks'] as $check) {
        printf("  %-4s  %s: %s\n", strtoupper($check['status']), $check['check'], $check['detail']);
    }
    if ($result['unpacked_to'] !== null) {
        echo "Unpacked files are in {$result['unpacked_to']} (they hold private data; delete them when done).\n";
    }
    echo $result['passed'] ? "PASSED\n" : "FAILED\n";
}

/** --keep: a whole number from 1 to 999, the same rule as the GitHub Action. */
function keep(array $options): ?int
{
    if (!isset($options['keep'])) {
        return null;
    }
    if (!is_string($options['keep']) || preg_match('/^[1-9]\d{0,2}$/D', $options['keep']) !== 1) {
        throw new \InvalidArgumentException('--keep must be a whole number from 1 to 999');
    }
    return (int) $options['keep'];
}

function main(array $argv): int
{
    try {
        [$command, $words, $options] = parseArgs($argv);
        if (isset($options['help'])) {
            echo HELP, "\n";
            return 0;
        }
        if (isset($options['version'])) {
            echo VERSION, "\n";
            return 0;
        }
        if (!in_array($command, ['deploy', 'rollback', 'status', 'drill'], true)) {
            throw new \InvalidArgumentException($command === null ? 'No command given.' : "Unknown command: $command");
        }
        $json = isset($options['json']);

        if ($command === 'drill') {
            if (count($words) !== 1) {
                throw new \InvalidArgumentException('drill needs one backup file.');
            }
            $maxGb = positive($options, 'max-gb') ?? 20.0;
            // Larger values do not fit in an integer and would turn into a negative limit.
            if ($maxGb > 1000000) {
                throw new \InvalidArgumentException('--max-gb must be at most 1000000');
            }
            $result = (new Drill((int) ($maxGb * 1024 ** 3)))->run($words[0], [
                'workdir' => $options['workdir'] ?? null,
                'keep' => isset($options['keep-files']),
                'require' => $options['require'] ?? [],
                'maxAgeDays' => positive($options, 'max-age-days'),
                'strict' => isset($options['strict']),
                'allowEmptyWeb' => isset($options['allow-empty-web']),
                'allowUnmarkedDumps' => isset($options['allow-unmarked-dumps']),
            ]);
            show($result, $json, $command);
            return $result['passed'] ? 0 : 1;
        }

        if ($words !== []) {
            throw new \InvalidArgumentException("Unexpected argument: {$words[0]}");
        }
        if (!isset($options['target'])) {
            throw new \InvalidArgumentException('--target is required.');
        }
        $keep = keep($options);
        $deployer = new Deployer([
            'home' => $options['home'] ?? (string) getenv('HOME'),
            'target' => $options['target'],
            'state' => $options['state-dir'] ?? null,
            'excludes' => $options['exclude'] ?? [],
        ]);
        if ($command === 'deploy') {
            if (!isset($options['source'])) {
                throw new \InvalidArgumentException('--source is required.');
            }
            $result = $deployer->deploy($options['source'], [
                'apply' => isset($options['apply']),
                'adopt' => isset($options['adopt']),
                'overwriteChanged' => isset($options['overwrite-changed']),
                'allowHandlerLoss' => isset($options['allow-handler-loss']),
                'keep' => $keep ?? 5,
                'label' => $options['label'] ?? null,
            ]);
            show($result, $json, $command);
            return $result['problems'] === [] ? 0 : 1;
        }
        $result = $command === 'rollback'
            ? $deployer->rollback([
                'apply' => isset($options['apply']),
                'discard' => isset($options['discard-changes']),
                'expect' => $options['backup'] ?? null,
            ])
            : $deployer->status();
        show($result, $json, $command);
        return 0;
    } catch (\InvalidArgumentException $error) {
        fwrite(STDERR, $error->getMessage() . "\nRun with --help for usage.\n");
        return 2;
    } catch (Refused $error) {
        fwrite(STDERR, 'Refused: ' . $error->getMessage() . "\n");
        return 1;
    } catch (\Throwable $error) {
        fwrite(STDERR, 'Error: ' . $error->getMessage() . "\n");
        return 1;
    }
}

exit(main(array_slice($_SERVER['argv'], 1)));
