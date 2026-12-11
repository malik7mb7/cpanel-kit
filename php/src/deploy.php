<?php

declare(strict_types=1);

namespace CpanelKit;

require_once __DIR__ . '/util.php';

/**
 * Deploy a folder of files into a folder of a cPanel account.
 *
 * Nothing is changed before every file that will be replaced or removed has
 * been copied to the state folder and the copies have been checked.
 */
final class Deployer
{
    /** Names that are never deployed, at any depth. */
    public const DEFAULT_EXCLUDES = [
        '.git', '.github', '.gitignore', '.gitattributes', '.env', '.env.*',
        '.cpanel.yml', 'node_modules', '.DS_Store', '.cpk-tmp-*',
    ];

    /** Folders of a cPanel home that a deploy must never write into. */
    private const SYSTEM_FOLDERS = [
        '.ssh', '.cpanel', '.cpanel-kit', 'etc', 'mail', 'ssl', 'logs', 'tmp', '.gnupg',
        '.trash', '.cagefs', '.cl.selector', '.htpasswds', 'access-logs', 'perl5',
        'virtualenv', 'nodevenv', '.softaculous', 'public_ftp', 'maildir', 'lscache',
        'cpanel3-skel', 'cpmove', 'domlogs', 'var', 'usr', 'bin', 'lib', 'lib64', 'dev', 'proc',
        '.cache', '.config', '.local', '.npm', '.composer', '.cphulk', '.spamassassin',
        '.mirrorsearch', '.fantasticodata', '.ftpquota', '.lastlogin', '.contactemail',
        '.pki', '.letsencrypt', '.acme.sh', '.wp-cli', '.nvm', '.cpan', '.cpaddons',
        '.razor', '.subaccounts', '.sqmail', '.imunify', '.imunify360', '.horde',
        '.php', '.pyenv', '.rvm', '.gem', '.bundle', '.pip', '.yarn', '.cpanel-datastore',
        '.cl.selector', '.cagefs', '.lscache', '.vscode-server', '.mozilla',
    ];

    private const HANDLER_MARK = '# php -- BEGIN cPanel-generated handler';

    private const STATE_MARK = '.cpanel-kit-state';

    private const BACKUP_NAME = '/^\d{6}-\d{8}T\d{6}Z-[0-9a-f]{8}$/';

    public readonly string $home;
    public readonly string $target;
    public readonly string $state;

    /** @var list<string> */
    private array $excludes;

    /** @var null|callable(string): void Called before each change; used by tests. */
    public $beforeChange = null;

    /** @var null|callable(string): void Called before each file is copied into a backup; used by tests. */
    public $beforeBackupCopy = null;

    /**
     * @param array{home:string, target:string, state?:?string, excludes?:list<string>} $options
     */
    public function __construct(array $options)
    {
        $homeRaw = slashes($options['home']);
        if ($homeRaw === '') {
            throw new Refused('The home folder is not set. Use --home.');
        }
        $this->home = realDir($homeRaw, 'Home folder');
        if (preg_match('~^([A-Za-z]:)?/?(home\d*|root|usr|var|etc)?$~', $this->home) === 1) {
            throw new Refused("Refusing to use {$this->home} as a home folder.");
        }
        $this->target = $this->resolveTarget(slashes($options['target']), $homeRaw);
        $this->excludes = array_merge(self::DEFAULT_EXCLUDES, $options['excludes'] ?? []);

        $state = $options['state'] ?? null;
        $state ??= $this->home . '/.cpanel-kit/' . basename($this->target) . '-' . substr(sha1($this->target), 0, 10);
        $this->state = resolveLoose($state, 'State folder');
        if (isWithin($this->state, $this->target) || isWithin($this->target, $this->state)) {
            throw new Refused('The state folder and the target must not contain one another.');
        }
        $this->assertStateFolder();
        foreach (['public_html', 'www'] as $web) {
            if (isWithin($this->state, $this->home . '/' . $web)) {
                throw new Refused('The state folder must not be inside the web folder: backups would be public.');
            }
        }
    }

    /**
     * A state folder that already holds other things must hold this tool's files:
     * the tool writes and removes backups there.
     */
    private function assertStateFolder(): void
    {
        $names = listNames($this->state);
        if ($names === []) {
            return;
        }
        if (is_link($this->state) || !is_dir($this->state)) {
            throw new Refused("The state folder is not a real folder: {$this->state}");
        }
        if (array_intersect($names, [self::STATE_MARK, 'manifest.json', 'sequence.json', 'journal.json', 'backups', 'lock']) === []) {
            throw new Refused("The state folder {$this->state} is not empty and has no files of this tool. "
                . 'Give an empty or new folder with --state-dir.');
        }
    }

    private function resolveTarget(string $target, string $homeRaw): string
    {
        assertCleanPath($target, 'Target');
        if (isAbsolute($target)) {
            $relative = null;
            foreach ([$this->home, $homeRaw] as $base) {
                if (isWithin($target, $base)) {
                    $relative = ltrim(substr($target, strlen($base)), '/');
                    break;
                }
            }
            if ($relative === null) {
                throw new Refused("The target must be inside the home folder {$this->home}.");
            }
        } else {
            $relative = $target;
        }
        $parts = array_values(array_filter(explode('/', $relative), static fn ($p) => $p !== ''));
        if ($parts === []) {
            throw new Refused('The target must be a folder inside the home folder, not the home folder itself.');
        }
        $lower = array_map('strtolower', $parts);
        // Every top-level dot folder of a cPanel home is configuration or a tool's data.
        if (in_array($lower[0], self::SYSTEM_FOLDERS, true) || str_starts_with($lower[0], '.')
            || array_intersect($lower, ['.ssh', '.cpanel', '.git']) !== []) {
            throw new Refused("Refusing to deploy into a system folder of the account: $relative");
        }
        $path = $this->home;
        foreach ($parts as $part) {
            $path .= '/' . $part;
            clearstatcache(true, $path);
            $real = realpath($path);
            if (is_link($path) || ($real !== false && pathKey(slashes($real)) !== pathKey($path))) {
                throw new Refused("The target is a link or goes through one: $path. Give the real folder instead.");
            }
            if (!is_dir($path)) {
                throw new Refused("The target folder does not exist: $path. Create it first.");
            }
        }
        return $path;
    }

    private function isExcluded(string $relative): bool
    {
        $prefix = '';
        foreach (explode('/', $relative) as $part) {
            $prefix = $prefix === '' ? $part : "$prefix/$part";
            foreach ($this->excludes as $pattern) {
                $pattern = trim($pattern, '/');
                if (fnmatch($pattern, $part) || fnmatch($pattern, $prefix)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<string, array{hash:string, file:string}> */
    private function scanSource(string $source): array
    {
        $files = [];
        $walk = function (string $dir, string $prefix) use (&$walk, &$files): void {
            $names = @scandir($dir);
            if ($names === false) {
                throw new Refused("Cannot read folder: $dir");
            }
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $relative = $prefix . $name;
                if ($this->isExcluded($relative)) {
                    continue;
                }
                $full = "$dir/$name";
                if (preg_match('/[\x00-\x1f\x7f\\\\]/', $name) === 1) {
                    throw new Refused('The source has a file name with control characters or a backslash.');
                }
                if (preg_match('//u', $name) !== 1) {
                    throw new Refused("The source has a file name that is not valid UTF-8, inside: $dir");
                }
                $real = realpath($full);
                if (is_link($full) || $real === false || pathKey(slashes($real)) !== pathKey($full)) {
                    throw new Refused("The source contains a link, which is not deployed: $relative");
                }
                if (is_dir($full)) {
                    $walk($full, "$relative/");
                } elseif (is_file($full)) {
                    $files[$relative] = ['hash' => hashFile($full), 'file' => $full];
                } else {
                    throw new Refused("The source contains something that is not a file or folder: $relative");
                }
            }
        };
        $walk($source, '');
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * What is at a path inside the target: "missing", "file", or "blocked"
     * (a link, a folder, or a parent that is not a real folder).
     */
    private function inspect(string $relative): string
    {
        $path = $this->target;
        $parts = explode('/', $relative);
        $last = count($parts) - 1;
        foreach ($parts as $i => $part) {
            $path .= '/' . $part;
            clearstatcache(true, $path);
            if (is_link($path)) {
                return 'blocked';
            }
            if (!file_exists($path)) {
                return 'missing';
            }
            $real = realpath($path);
            if ($real === false || pathKey(slashes($real)) !== pathKey($path)) {
                return 'blocked';
            }
            if ($i < $last ? !is_dir($path) : !is_file($path)) {
                return 'blocked';
            }
        }
        return 'file';
    }

    private function manifest(): ?array
    {
        $manifest = readJson($this->state . '/manifest.json');
        if ($manifest !== null && pathKey((string) ($manifest['target'] ?? '')) !== pathKey($this->target)) {
            throw new Refused('This state folder belongs to another target.');
        }
        return $manifest;
    }

    private function journal(): ?array
    {
        return readJson($this->state . '/journal.json');
    }

    /**
     * Compare the source with the target. Reads only.
     *
     * @param array{adopt?:bool, overwriteChanged?:bool, allowHandlerLoss?:bool} $allow
     */
    public function plan(string $source, array $allow = []): array
    {
        $source = realDir(slashes($source), 'Source');
        foreach (['target' => $this->target, 'state folder' => $this->state] as $name => $other) {
            if (isWithin($source, $other) || isWithin($other, $source)) {
                throw new Refused("The source and the $name must not contain one another.");
            }
        }
        $files = $this->scanSource($source);
        if ($files === []) {
            throw new Refused('The source has no files to deploy.');
        }
        $previous = $this->manifest()['files'] ?? [];

        $changes = [];
        $tracked = [];
        $problems = [];
        $notes = [];
        $unchanged = 0;

        foreach ($files as $relative => $info) {
            $relative = (string) $relative;
            $before = $previous[$relative] ?? null;
            $kind = $this->inspect($relative);
            if ($kind === 'blocked') {
                $problems[] = "$relative: the target has a link or a folder/file clash at this path.";
                continue;
            }
            if ($kind === 'missing') {
                $changes[] = ['path' => $relative, 'action' => 'create', 'old' => null, 'new' => $info['hash'], 'file' => $info['file']];
                $tracked[$relative] = ['hash' => $info['hash'], 'created' => true, 'owned' => true];
                continue;
            }
            $full = $this->target . '/' . $relative;
            $current = hashFile($full);
            // "owned": the tool wrote this file, or the user allowed it with --adopt.
            $owned = !empty($before['owned']) || !empty($allow['adopt']);
            $tracked[$relative] = ['hash' => $info['hash'], 'created' => (bool) ($before['created'] ?? false),
                'owned' => $owned || $current !== $info['hash']];
            if ($current === $info['hash']) {
                $unchanged++;
                continue;
            }
            if (!$owned) {
                $problems[] = "$relative: exists on the server and was not deployed by this tool (use --adopt to replace it).";
            } elseif ($before !== null && $before['hash'] !== $current && empty($allow['overwriteChanged'])) {
                $problems[] = "$relative: was changed on the server after the last deploy (use --overwrite-changed to replace it).";
            }
            if (basename($relative) === '.htaccess' && empty($allow['allowHandlerLoss'])
                && str_contains((string) file_get_contents($full), self::HANDLER_MARK)
                && !str_contains((string) file_get_contents($info['file']), self::HANDLER_MARK)) {
                $problems[] = "$relative: the new file drops the PHP handler block that cPanel added, so the PHP version of the site "
                    . 'could change (copy the block into your file, or use --allow-handler-loss).';
            }
            $changes[] = ['path' => $relative, 'action' => 'update', 'old' => $current, 'new' => $info['hash'], 'file' => $info['file']];
        }

        foreach ($previous as $relative => $before) {
            $relative = (string) $relative;
            if (isset($files[$relative])) {
                continue;
            }
            if ($this->isExcluded($relative)) {
                $tracked[$relative] = $before;
                continue;
            }
            assertCleanPath($relative, 'Path in the manifest');
            $kind = $this->inspect($relative);
            if ($kind === 'missing') {
                continue;
            }
            $current = $kind === 'file' ? hashFile($this->target . '/' . $relative) : null;
            if ($before['created'] && $current === $before['hash']) {
                if ($kind === 'file' && basename($relative) === '.htaccess' && empty($allow['allowHandlerLoss'])
                    && str_contains((string) file_get_contents($this->target . '/' . $relative), self::HANDLER_MARK)) {
                    $problems[] = "$relative: it is no longer in the source, and removing it would drop the PHP handler block that "
                        . 'cPanel added, so the PHP version of the site could change (keep the file in the source, or use --allow-handler-loss).';
                }
                $changes[] = ['path' => $relative, 'action' => 'delete', 'old' => $current, 'new' => null, 'file' => null];
            } else {
                $why = $before['created'] ? 'it was changed on the server' : 'this tool did not create it';
                $notes[] = "$relative: no longer in the source, but left in place because $why.";
            }
        }

        foreach (array_keys($files) as $relative) {
            if (preg_match('~(\.(sql|pem|key|bak)|(^|/)id_(rsa|ed25519))$~i', (string) $relative) === 1) {
                $notes[] = "$relative: this looks like a private file. Check that it should be on a web server.";
            }
        }

        return [
            'source' => $source,
            'target' => $this->target,
            'changes' => $changes,
            'tracked' => $tracked,
            'unchanged' => $unchanged,
            'problems' => $problems,
            'notes' => $notes,
        ];
    }

    /**
     * Hold two exclusive locks while $work runs: one for the target folder (so two
     * runs with different state folders cannot work on the same target) and one
     * for the state folder.
     */
    private function locked(callable $work): mixed
    {
        $this->assertStateFolder();
        $locks = $this->home . '/.cpanel-kit/locks';
        makeDir($locks, 0700);
        makeDir($this->state, 0700);
        @chmod($this->state, 0700);
        if (!is_file($this->state . '/' . self::STATE_MARK)) {
            @file_put_contents($this->state . '/' . self::STATE_MARK, "cpanel-kit state folder\n");
        }
        $handles = [];
        try {
            foreach (["$locks/" . sha1(pathKey($this->target)) . '.lock', $this->state . '/lock'] as $file) {
                $handle = @fopen($file, 'c');
                if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
                    if ($handle !== false) {
                        fclose($handle);
                    }
                    throw new Refused('Another deploy or rollback is running for this target.');
                }
                $handles[] = $handle;
            }
            return $work();
        } finally {
            foreach ($handles as $handle) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    /** Copy $from to $to through a temporary file next to $to, and check the content. */
    private function putFile(string $from, string $to, string $hash, int $mode, string $tag): void
    {
        $temp = dirname($to) . "/.cpk-tmp-$tag-" . randomId();
        try {
            $out = @fopen($temp, 'xb');
            $in = @fopen($from, 'rb');
            if ($out === false || $in === false || stream_copy_to_stream($in, $out) === false) {
                throw new Refused('Cannot write into: ' . dirname($to));
            }
            fclose($in);
            fclose($out);
            if (hashFile($temp) !== $hash) {
                throw new Refused("The copy of $from does not match. Is the disk full?");
            }
            @chmod($temp, $mode);
            if (!@rename($temp, $to)) {
                throw new Refused("Cannot replace file: $to");
            }
        } finally {
            clearstatcache(true, $temp);
            if (file_exists($temp)) {
                @unlink($temp);
            }
        }
    }

    /** Create the missing parent folders of a path inside the target. */
    private function makeParents(string $relative): void
    {
        $path = $this->target;
        foreach (array_slice(explode('/', $relative), 0, -1) as $part) {
            $path .= '/' . $part;
            clearstatcache(true, $path);
            if (is_link($path) || (file_exists($path) && !is_dir($path))) {
                throw new Refused("Cannot create folder: $path is in the way.");
            }
            if (!file_exists($path)) {
                if (!@mkdir($path, 0755)) {
                    throw new Refused("Cannot create folder: $path");
                }
                @chmod($path, 0755);
            }
        }
    }

    /** @return list<string> Folders that the new files will need, shallowest first. */
    private function missingDirs(array $changes): array
    {
        $dirs = [];
        foreach ($changes as $change) {
            if ($change['action'] !== 'create') {
                continue;
            }
            $prefix = '';
            foreach (array_slice(explode('/', $change['path']), 0, -1) as $part) {
                $prefix = $prefix === '' ? $part : "$prefix/$part";
                clearstatcache(true, $this->target . '/' . $prefix);
                if (!file_exists($this->target . '/' . $prefix)) {
                    $dirs[$prefix] = true;
                }
            }
        }
        return array_map('strval', array_keys($dirs));
    }

    private function backupDir(string $id): string
    {
        if (preg_match(self::BACKUP_NAME, $id) !== 1) {
            throw new Refused('The backup name in the state folder is not valid.');
        }
        return $this->state . '/backups/' . $id;
    }

    /** @return list<string> Folders in backups/ that have a backup name, whether finished or not. */
    private function backupFolders(): array
    {
        $found = array_values(array_filter(
            listNames($this->state . '/backups'),
            static fn ($name) => preg_match(self::BACKUP_NAME, $name) === 1,
        ));
        sort($found, SORT_STRING);
        return $found;
    }

    /** @return list<string> Complete backups (they have backup.json), oldest first. */
    public function backups(): array
    {
        return array_values(array_filter($this->backupFolders(), function (string $name): bool {
            clearstatcache(true, $this->state . "/backups/$name/backup.json");
            return is_file($this->state . "/backups/$name/backup.json");
        }));
    }

    /** Check that every saved copy of a backup is present and unharmed. */
    public function verifyBackup(string $id): array
    {
        $dir = $this->backupDir($id);
        $record = readJson("$dir/backup.json");
        if ($record === null) {
            throw new Refused("Backup $id is not available. Nothing was changed.");
        }
        if (pathKey((string) $record['target']) !== pathKey($this->target)) {
            throw new Refused("Backup $id belongs to another target. Nothing was changed.");
        }
        foreach ($record['changes'] as $change) {
            assertCleanPath($change['path'], 'Path in the backup');
            if ($change['old'] === null) {
                continue;
            }
            $copy = "$dir/files/{$change['path']}";
            clearstatcache(true, $copy);
            if (!is_file($copy) || is_link($copy) || hashFile($copy) !== $change['old']) {
                throw new Refused("Backup $id is damaged at {$change['path']}. Nothing was changed.");
            }
        }
        return $record;
    }

    private function createBackup(array $changes, ?array $manifest): string
    {
        $last = (int) (readJson($this->state . '/sequence.json')['last'] ?? 0);
        foreach ($this->backupFolders() as $name) {
            $last = max($last, (int) $name);
        }
        $id = sprintf('%06d-%s-%s', $last + 1, gmdate('Ymd\THis\Z'), randomId());
        $dir = $this->backupDir($id);
        try {
            $this->writeBackup($id, $dir, $changes, $manifest, $last);
        } catch (\Throwable $error) {
            // A half-written backup must never stay: it would look like a real one.
            removeTree($dir);
            throw $error;
        }
        return $id;
    }

    private function writeBackup(string $id, string $dir, array $changes, ?array $manifest, int $last): void
    {
        makeDir("$dir/files", 0700);

        $records = [];
        foreach ($changes as $change) {
            $record = ['path' => $change['path'], 'action' => $change['action'], 'old' => $change['old'], 'new' => $change['new'], 'mode' => null];
            if ($change['old'] !== null) {
                if ($this->beforeBackupCopy !== null) {
                    ($this->beforeBackupCopy)($change['path']);
                }
                $from = $this->target . '/' . $change['path'];
                $to = "$dir/files/{$change['path']}";
                makeDir(dirname($to), 0700);
                if (!@copy($from, $to) || hashFile($to) !== $change['old']) {
                    throw new Refused("Backup failed at {$change['path']}. Nothing was changed.");
                }
                $record['mode'] = fileperms($from) & 0777;
            }
            $records[] = $record;
        }
        writeJson("$dir/backup.json", [
            'id' => $id,
            'target' => $this->target,
            'created_at' => gmdate('c'),
            'changes' => $records,
            'created_dirs' => $this->missingDirs($changes),
            'previous_manifest' => $manifest,
        ]);
        writeJson($this->state . '/sequence.json', ['last' => $last + 1]);
        $this->verifyBackup($id);
    }

    /**
     * Deploy. Without apply=true only the plan is returned and nothing is written.
     *
     * @param array{apply?:bool, adopt?:bool, overwriteChanged?:bool, allowHandlerLoss?:bool, keep?:int, label?:?string} $options
     */
    public function deploy(string $source, array $options = []): array
    {
        $check = function () use ($source, $options): array {
            if ($this->journal() !== null) {
                throw new Refused('The last run did not finish. Run "rollback" first.');
            }
            return $this->plan($source, $options);
        };
        if (empty($options['apply'])) {
            return $check() + ['applied' => false, 'backup' => null];
        }
        return $this->locked(function () use ($check, $options): array {
            $plan = $check();
            if ($plan['problems'] !== []) {
                return $plan + ['applied' => false, 'backup' => null];
            }
            $manifest = $this->manifest();
            $new = [
                'target' => $this->target,
                'files' => $plan['tracked'],
                'backup' => $manifest['backup'] ?? null,
                'label' => $options['label'] ?? null,
                'deployed_at' => gmdate('c'),
            ];
            if ($plan['changes'] === []) {
                writeJson($this->state . '/manifest.json', $new);
                return $plan + ['applied' => true, 'backup' => null];
            }

            $id = $this->createBackup($plan['changes'], $manifest);
            writeJson($this->state . '/journal.json', ['backup' => $id, 'status' => 'deploying']);
            $started = [];
            try {
                foreach ($plan['changes'] as $change) {
                    $this->applyChange($change, $id);
                    $started[] = $change['path'];
                }
                $new['backup'] = $id;
                writeJson($this->state . '/manifest.json', $new);
            } catch (\Throwable $error) {
                $reason = $error->getMessage();
                try {
                    $this->undo($id, false, true, $started);
                } catch (\Throwable $second) {
                    throw new Refused("Deploy failed ($reason) and could not be undone ({$second->getMessage()}). Backup $id is kept. Run \"rollback\".");
                }
                throw new Refused("Deploy failed and was undone, the target is as before: $reason");
            }
            unlink($this->state . '/journal.json');
            $this->prune(max(1, (int) ($options['keep'] ?? 5)), $id);
            return $plan + ['applied' => true, 'backup' => $id];
        });
    }

    private function applyChange(array $change, string $id): void
    {
        $relative = $change['path'];
        if ($this->beforeChange !== null) {
            ($this->beforeChange)($relative);
        }
        $full = $this->target . '/' . $relative;
        $kind = $this->inspect($relative);
        $current = $kind === 'file' ? hashFile($full) : null;
        if ($kind === 'blocked' || $current !== $change['old']) {
            throw new Refused("$relative changed while the deploy was running.");
        }
        if ($change['action'] === 'delete') {
            if (!@unlink($full)) {
                throw new Refused("Cannot remove file: $relative");
            }
            return;
        }
        $this->makeParents($relative);
        $mode = $kind === 'file' ? (fileperms($full) & 0777) : 0644;
        $this->putFile($change['file'], $full, $change['new'], $mode, $id);
    }

    /**
     * Put the target back as it was before the deploy that made backup $id.
     * Files changed since then stop the run unless $discard is true.
     * With $only, just those paths are put back (the ones a failed run had
     * already changed), so a file edited by someone else is left alone.
     *
     * @param null|list<string> $only
     * @return array{restored:list<string>, removed:list<string>, discarded:list<string>}
     */
    private function undo(string $id, bool $discard, bool $apply = true, ?array $only = null): array
    {
        $record = $this->verifyBackup($id);
        $dir = $this->backupDir($id);
        $restore = [];
        $remove = [];
        $changed = [];
        foreach ($record['changes'] as $change) {
            $relative = $change['path'];
            if ($only !== null && !in_array($relative, $only, true)) {
                continue;
            }
            $kind = $this->inspect($relative);
            if ($kind === 'blocked') {
                throw new Refused("$relative: there is a link or a folder/file clash at this path. Fix it by hand. Nothing was changed.");
            }
            $current = $kind === 'file' ? hashFile($this->target . '/' . $relative) : null;
            if ($current === $change['old']) {
                continue;
            }
            // Anything other than what the deploy wrote was edited since.
            if ($current !== $change['new']) {
                $changed[$relative] = $current !== null;
            }
            if ($change['old'] === null) {
                $remove[] = $change;
            } else {
                $restore[] = $change;
            }
        }
        $result = [
            'restored' => array_column($restore, 'path'),
            'removed' => array_column($remove, 'path'),
            'discarded' => array_map('strval', array_keys($changed)),
        ];
        if (!$apply) {
            return $result;
        }
        if ($changed !== [] && !$discard) {
            throw new Refused('These files changed after the deploy: ' . implode(', ', $result['discarded'])
                . '. Use --discard-changes to replace them (a copy is kept). Nothing was changed.');
        }
        foreach ($changed as $relative => $exists) {
            if ($exists) {
                $from = $this->target . '/' . $relative;
                $copy = "$dir/discarded/$relative";
                makeDir(dirname($copy), 0700);
                if (!@copy($from, $copy) || hashFile($copy) !== hashFile($from)) {
                    throw new Refused("Cannot save a copy of $relative. Nothing was changed.");
                }
            }
        }
        // From here on the target changes, so a killed run must be noticed.
        writeJson($this->state . '/journal.json', ['backup' => $id, 'status' => 'rolling-back']);
        foreach ($restore as $change) {
            $this->makeParents($change['path']);
            $this->putFile("$dir/files/{$change['path']}", $this->target . '/' . $change['path'], $change['old'], $change['mode'] ?? 0644, $id);
        }
        foreach ($remove as $change) {
            if (!@unlink($this->target . '/' . $change['path'])) {
                throw new Refused("Cannot remove file: {$change['path']}");
            }
        }
        // Temporary files that a killed run may have left carry the backup name.
        $parents = [];
        foreach ($record['changes'] as $change) {
            $parents[dirname($change['path'])] = true;
        }
        foreach (array_keys($parents) as $parent) {
            $parent = (string) $parent;
            $folder = $parent === '.' ? $this->target : $this->target . '/' . $parent;
            foreach (listNames($folder) as $name) {
                if (str_starts_with($name, ".cpk-tmp-$id-")) {
                    @unlink("$folder/$name");
                }
            }
        }
        // Remove folders the deploy created, only if they are empty now.
        foreach (array_reverse($record['created_dirs']) as $created) {
            assertCleanPath($created, 'Folder in the backup');
            $folder = $this->target . '/' . $created;
            clearstatcache(true, $folder);
            if (is_dir($folder) && !is_link($folder) && listNames($folder) === []) {
                @rmdir($folder);
            }
        }
        if ($record['previous_manifest'] === null) {
            clearstatcache(true, $this->state . '/manifest.json');
            if (file_exists($this->state . '/manifest.json')) {
                unlink($this->state . '/manifest.json');
            }
        } else {
            writeJson($this->state . '/manifest.json', $record['previous_manifest']);
        }
        file_put_contents("$dir/rolled-back", gmdate('c') . "\n");
        unlink($this->state . '/journal.json');
        return $result;
    }

    /**
     * Undo the last deploy (or the one that did not finish).
     *
     * With "expect", refuses unless that backup is the one that would be used.
     *
     * @param array{apply?:bool, discard?:bool, expect?:?string} $options
     */
    public function rollback(array $options = []): array
    {
        $apply = !empty($options['apply']);
        $discard = !empty($options['discard']);
        $expect = $options['expect'] ?? null;
        $work = function () use ($apply, $discard, $expect): array {
            $id = $this->journal()['backup'] ?? $this->manifest()['backup'] ?? null;
            if ($id === null) {
                throw new Refused('There is no deploy to roll back.');
            }
            if ($expect !== null && $expect !== $id) {
                throw new Refused("The last deploy is $id, not $expect: another run came in between. Nothing was changed.");
            }
            return ['backup' => $id, 'applied' => $apply] + $this->undo($id, $discard, $apply);
        };
        return $apply ? $this->locked($work) : $work();
    }

    public function status(): array
    {
        $manifest = $this->manifest();
        $journal = $this->journal();
        return [
            'target' => $this->target,
            'state' => $this->state,
            'managed_files' => count($manifest['files'] ?? []),
            'deployed_at' => $manifest['deployed_at'] ?? null,
            'label' => $manifest['label'] ?? null,
            'rollback_would_undo' => $journal['backup'] ?? $manifest['backup'] ?? null,
            'unfinished_run' => $journal !== null,
            'backups' => $this->backups(),
        ];
    }

    /**
     * Keep the newest $keep backups that can still be rolled back to. Used ones
     * are removed, unless they hold copies of edits that were discarded.
     * Only touches the state folder.
     */
    private function prune(int $keep, string $current): void
    {
        $usable = [];
        $complete = $this->backups();
        foreach ($this->backupFolders() as $id) {
            // A folder without backup.json is what a killed or failed backup left. It is not a backup.
            if (!in_array($id, $complete, true) && $id !== $current) {
                removeTree($this->backupDir($id));
            }
        }
        foreach ($complete as $id) {
            $dir = $this->backupDir($id);
            clearstatcache(true, "$dir/rolled-back");
            if (!file_exists("$dir/rolled-back")) {
                $usable[] = $id;
            } elseif (!is_dir("$dir/discarded")) {
                removeTree($dir);
            }
        }
        foreach (array_slice($usable, 0, max(0, count($usable) - $keep)) as $id) {
            if ($id !== $current) {
                removeTree($this->backupDir($id));
            }
        }
    }
}
