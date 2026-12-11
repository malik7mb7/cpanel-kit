<?php

declare(strict_types=1);

namespace CpanelKit;

require_once __DIR__ . '/util.php';

/** Sequential reader for a .tar or .tar.gz file that fails on a cut or damaged archive. */
final class ArchiveStream
{
    /** @var resource */
    private $handle;
    private ?\InflateContext $inflate = null;
    private bool $gzip;
    private bool $ended = false;
    private string $buffer = '';
    private int $fed = 0;

    public function __construct(string $path)
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new Refused("Cannot open the archive: $path");
        }
        $this->handle = $handle;
        $this->gzip = fread($handle, 2) === "\x1f\x8b";
        rewind($handle);
        if ($this->gzip) {
            $this->start();
        }
    }

    private function start(): void
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            throw new Refused('Cannot start decompression.');
        }
        $this->inflate = $context;
        $this->fed = 0;
        $this->ended = false;
    }

    private function fill(): bool
    {
        // Small input chunks keep memory low even for very compressible data.
        $chunk = fread($this->handle, 8192);
        if ($chunk === false || $chunk === '') {
            if ($this->gzip && !$this->ended) {
                throw new Refused('The archive is cut short: the compressed data does not end properly.');
            }
            return false;
        }
        if (!$this->gzip) {
            $this->buffer .= $chunk;
            return true;
        }
        while ($chunk !== '') {
            if ($this->ended) {
                // A gzip file may hold several members; anything else is padding.
                if (!str_starts_with($chunk, "\x1f\x8b")) {
                    return false;
                }
                $this->start();
            }
            $out = @inflate_add($this->inflate, $chunk);
            if ($out === false) {
                throw new Refused('The archive is damaged: decompression failed.');
            }
            $this->buffer .= $out;
            $this->fed += strlen($chunk);
            if (inflate_get_status($this->inflate) !== ZLIB_STREAM_END) {
                break;
            }
            $this->ended = true;
            $unused = $this->fed - inflate_get_read_len($this->inflate);
            $chunk = $unused > 0 ? substr($chunk, -$unused) : '';
        }
        return true;
    }

    /** Read exactly $length bytes. */
    public function read(int $length): string
    {
        while (strlen($this->buffer) < $length) {
            if (!$this->fill()) {
                throw new Refused('The archive is cut short.');
            }
        }
        $data = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);
        return $data;
    }

    /** Read to the end so that the checksum of the last block is verified. */
    public function finish(): void
    {
        $this->buffer = '';
        while ($this->fill()) {
            $this->buffer = '';
        }
        if ($this->gzip && !$this->ended) {
            throw new Refused('The archive is cut short: the compressed data does not end properly.');
        }
        fclose($this->handle);
    }
}

/**
 * Unpack a cPanel backup into a new private folder and check what is in it.
 * Link and device entries are counted but never created.
 */
final class Drill
{
    private int $bytes = 0;
    private int $files = 0;
    private int $folders = 0;
    private int $links = 0;
    private int $special = 0;
    private int $renamed = 0;
    private int $unsafe = 0;

    public function __construct(private int $maxBytes = 21474836480)
    {
    }

    /** Turn an entry name into a safe relative path, or null if it must not be written. */
    public static function safeName(string $name, bool $windows): ?string
    {
        if (str_contains($name, "\0") || str_starts_with($name, '/')) {
            return null;
        }
        $parts = [];
        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return null;
            }
            if ($windows) {
                $part = rtrim((string) preg_replace('/[\x00-\x1f<>:"|?*\\\\]/', '_', $part), '. ');
                if ($part === '') {
                    $part = '_';
                }
                if (preg_match('/^(con|prn|aux|nul|com\d|lpt\d)(\..*)?$/i', $part) === 1) {
                    $part = "_$part";
                }
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    private static function number(string $field): int
    {
        if ($field !== '' && (ord($field[0]) & 0x80) !== 0) {
            $value = ord($field[0]) & 0x7f;
            for ($i = 1, $n = strlen($field); $i < $n; $i++) {
                if ($value > (PHP_INT_MAX >> 8)) {
                    throw new Refused('The archive has an impossible size field.');
                }
                $value = ($value << 8) | ord($field[$i]);
            }
            return $value;
        }
        $text = trim($field, " \0");
        if ($text !== '' && preg_match('/^[0-7]+$/', $text) !== 1) {
            throw new Refused('The archive is damaged: a header has an invalid number.');
        }
        return $text === '' ? 0 : (int) octdec($text);
    }

    private static function paxRecords(string $data): array
    {
        $records = [];
        while ($data !== '' && preg_match('/^(\d+) /', $data, $m) === 1) {
            $length = (int) $m[1];
            if ($length <= strlen($m[0]) || $length > strlen($data)) {
                break;
            }
            $record = substr($data, strlen($m[0]), $length - strlen($m[0]) - 1);
            $data = substr($data, $length);
            [$key, $value] = array_pad(explode('=', $record, 2), 2, '');
            $records[$key] = $value;
        }
        return $records;
    }

    /** Extract one archive into $root, which must be a folder made by this tool. */
    private function extract(string $archive, string $root): void
    {
        $stream = new ArchiveStream($archive);
        $windows = PHP_OS_FAMILY === 'Windows';
        $longName = null;
        $pax = [];
        $entries = 0;
        while (true) {
            $header = $stream->read(512);
            if ($header === str_repeat("\0", 512)) {
                break;
            }
            $stored = self::number(substr($header, 148, 8));
            if ($stored !== array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)))) {
                throw new Refused('The archive is damaged: a header checksum does not match.');
            }
            $type = $header[156];
            $size = self::number(substr($header, 124, 12));
            if ($type === 'L' || $type === 'K' || $type === 'x' || $type === 'g') {
                if ($size < 0 || $size > 1048576) {
                    throw new Refused('The archive has an oversized name record.');
                }
                $data = $stream->read($size);
                $stream->read((512 - $size % 512) % 512);
                if ($type === 'L') {
                    $longName = rtrim($data, "\0");
                } elseif ($type === 'x') {
                    $pax = self::paxRecords($data);
                }
                continue;
            }
            $name = explode("\0", substr($header, 0, 100))[0];
            if (substr($header, 257, 6) === "ustar\0") {
                $prefix = explode("\0", substr($header, 345, 155))[0];
                $name = $prefix === '' ? $name : "$prefix/$name";
            }
            $name = $pax['path'] ?? $longName ?? $name;
            if (isset($pax['size'])) {
                // Only plain digits: "-1", "1e3" or "12abc" would make the reader lose its place.
                if (preg_match('/^\d{1,18}$/', $pax['size']) !== 1) {
                    throw new Refused('The archive is damaged: an extended header has an invalid size.');
                }
                $size = (int) $pax['size'];
            }
            $longName = null;
            $pax = [];
            $entries++;

            // Folders, links and devices carry no data.
            if (in_array($type, ['1', '2', '3', '4', '5', '6'], true)) {
                $size = 0;
            }
            $isDir = $type === '5';
            $isFile = $type === '0' || $type === "\0" || $type === '7';
            $safe = self::safeName($name, $windows);
            $target = null;
            if ($safe === null) {
                $this->unsafe++;
            } elseif ($type === '1' || $type === '2') {
                $this->links++;
            } elseif (!$isDir && !$isFile) {
                $this->special++;
            } elseif ($safe !== '') {
                if ($safe !== trim((string) preg_replace('~(^|/)(\./)+~', '$1', $name), '/')) {
                    $this->renamed++;
                }
                $target = "$root/$safe";
            }

            $out = null;
            if ($isDir && $target !== null) {
                if (!is_dir($target) && !@mkdir($target, 0700, true)) {
                    throw new Refused('Cannot create a folder while unpacking (name clash or path too long).');
                }
                $this->folders++;
            } elseif ($isFile && $target !== null) {
                $this->bytes += $size;
                if ($size < 0 || $this->bytes > $this->maxBytes) {
                    throw new Refused('The archive unpacks to more than the size limit. Raise --max-gb if that is expected.');
                }
                $parent = dirname($target);
                if (!is_dir($parent) && !@mkdir($parent, 0700, true)) {
                    throw new Refused('Cannot create a folder while unpacking (name clash or path too long).');
                }
                // Never write over an entry already unpacked.
                for ($n = 1; file_exists($target); $n++) {
                    $target = "$root/$safe~$n";
                }
                $out = @fopen($target, 'xb');
                if ($out === false) {
                    throw new Refused('Cannot create a file while unpacking (name or path too long, or disk full).');
                }
                $this->files++;
            }
            for ($left = $size; $left > 0; $left -= strlen($data)) {
                $data = $stream->read(min($left, 65536));
                if ($out !== null && fwrite($out, $data) !== strlen($data)) {
                    throw new Refused('Cannot write while unpacking. Is the disk full?');
                }
            }
            if ($out !== null) {
                fclose($out);
            }
            if ($size % 512 !== 0) {
                $stream->read(512 - $size % 512);
            }
        }
        $stream->finish();
        if ($entries === 0) {
            throw new Refused('The archive is empty.');
        }
    }

    /** The folder that holds the account data: the unpack root or its only subfolder. */
    private static function accountRoot(string $root): string
    {
        $names = listNames($root);
        if (count($names) === 1 && is_dir("$root/{$names[0]}") && !in_array($names[0], ['homedir', 'mysql'], true)) {
            return "$root/{$names[0]}";
        }
        return $root;
    }

    /** "complete" (end marker), "ends-cleanly" (no marker), "truncated" or "empty". */
    public static function dumpState(string $path): string
    {
        clearstatcache(true, $path);
        $size = filesize($path);
        if ($size === 0 || $size === false) {
            return 'empty';
        }
        $handle = fopen($path, 'rb');
        fseek($handle, max(0, $size - 65536));
        $tail = rtrim((string) stream_get_contents($handle));
        fclose($handle);
        if ($tail === '') {
            return 'empty';
        }
        $newline = strrpos($tail, "\n");
        $last = $newline === false ? $tail : substr($tail, $newline + 1);
        if (str_starts_with($last, '-- Dump completed')) {
            return 'complete';
        }
        return str_ends_with($last, ';') || str_ends_with($last, '*/') || str_starts_with($last, '--') ? 'ends-cleanly' : 'truncated';
    }

    private static function countFiles(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        $walker = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($walker as $item) {
            $count += $item->isFile() ? 1 : 0;
        }
        return $count;
    }

    /** Time written in a cPanel backup name: backup-MM.DD.YYYY_HH-mm-ss_user.tar.gz. */
    public static function timeFromName(string $name): ?int
    {
        if (preg_match('/^backup-(\d{1,2})\.(\d{1,2})\.(\d{4})_(\d{2})-(\d{2})-(\d{2})_/', $name, $m) !== 1) {
            return null;
        }
        if (!checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
            return null;
        }
        return gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[1], (int) $m[2], (int) $m[3]);
    }

    /**
     * Run the drill once. Use a new object for every archive.
     *
     * @param array{workdir?:?string, keep?:bool, require?:list<string>, maxAgeDays?:?float, strict?:bool, now?:int, allowEmptyWeb?:bool, allowUnmarkedDumps?:bool} $options
     */
    public function run(string $archive, array $options = []): array
    {
        if (!extension_loaded('zlib')) {
            throw new Refused('The drill needs the PHP zlib extension.');
        }
        if (!is_file($archive)) {
            throw new Refused("Archive not found: $archive");
        }
        $required = [];
        foreach ($options['require'] ?? [] as $path) {
            $path = trim(slashes($path), '/');
            assertCleanPath($path, '--require path');
            $required[] = $path;
        }
        $workdir = realDir(slashes($options['workdir'] ?? sys_get_temp_dir()), 'Work folder');
        foreach (explode('/', strtolower($workdir)) as $part) {
            if ($part === 'public_html' || $part === 'www') {
                throw new Refused('The work folder must not be inside a web folder: a backup holds passwords and private keys.');
            }
        }
        $root = rtrim($workdir, '/') . '/cpanel-kit-drill-' . randomId(6);
        if (!@mkdir($root, 0700)) {
            throw new Refused("Cannot create a folder in: $workdir");
        }

        $checks = [];
        $databases = [];
        $add = static function (string $name, string $status, string $detail) use (&$checks): void {
            $checks[] = ['check' => $name, 'status' => $status, 'detail' => $detail];
        };
        try {
            $account = null;
            try {
                $this->extract($archive, $root);
                $add('archive', 'pass', "Read to the end: {$this->files} files, {$this->folders} folders, {$this->bytes} bytes.");
                $account = self::accountRoot($root);
                if (is_file("$account/homedir.tar")) {
                    if (!is_dir("$account/homedir") && !mkdir("$account/homedir", 0700)) {
                        throw new Refused('Cannot create the homedir folder.');
                    }
                    $this->extract("$account/homedir.tar", "$account/homedir");
                    $add('homedir.tar', 'pass', 'The inner home folder archive was read to the end.');
                }
            } catch (Refused $error) {
                $account = null;
                $add('archive', 'fail', $error->getMessage());
            }

            if ($this->unsafe > 0) {
                $add('paths', 'fail', "{$this->unsafe} entries try to write outside the folder. They were not written. Do not unpack this file with other tools.");
            }
            if ($this->links > 0 || $this->special > 0) {
                $add('links', 'info', "{$this->links} links and {$this->special} special entries were not created.");
            }
            if ($this->renamed > 0) {
                $add('names', 'info', "{$this->renamed} names were changed because this system cannot store them.");
            }

            if ($account !== null) {
                if (is_dir("$account/homedir")) {
                    $add('home folder', 'pass', 'homedir is present.');
                    $web = self::countFiles("$account/homedir/public_html");
                    $add('web files', $web > 0 ? 'pass' : (empty($options['allowEmptyWeb']) ? 'fail' : 'warn'),
                        "$web files in homedir/public_html." . ($web > 0 || !empty($options['allowEmptyWeb']) ? '' : ' A backup without the website cannot restore it (--allow-empty-web if the account has no website).'));
                } else {
                    $add('home folder', 'fail', 'No homedir folder and no homedir.tar: this does not look like a full account backup.');
                }
                foreach (listNames("$account/mysql") as $name) {
                    $path = "$account/mysql/$name";
                    if (str_ends_with($name, '.sql') && is_file($path)) {
                        $databases[] = ['name' => substr($name, 0, -4), 'bytes' => filesize($path), 'dump' => self::dumpState($path)];
                    }
                }
                $broken = array_filter($databases, static fn ($d) => $d['dump'] === 'truncated' || $d['dump'] === 'empty');
                $unmarked = array_filter($databases, static fn ($d) => $d['dump'] === 'ends-cleanly');
                $unmarkedStatus = empty($options['allowUnmarkedDumps']) ? 'fail' : 'warn';
                if ($databases === []) {
                    $add('databases', 'warn', 'No database dumps in mysql/.');
                } elseif ($broken !== []) {
                    $add('databases', 'fail', 'Cut or empty dumps: ' . implode(', ', array_column($broken, 'name')) . '.');
                } elseif ($unmarked !== []) {
                    $add('databases', $unmarkedStatus, 'No "Dump completed" line in: ' . implode(', ', array_column($unmarked, 'name'))
                        . '. The dump may be cut' . (empty($options['allowUnmarkedDumps']) ? ' (--allow-unmarked-dumps if it was made without that line).' : '.'));
                } else {
                    $add('databases', 'pass', 'Every dump ends with its "Dump completed" line (' . count($databases) . ' found).');
                }
                foreach ($required as $path) {
                    $full = "$account/$path";
                    clearstatcache(true, $full);
                    $found = file_exists($full);
                    $empty = $found && (is_file($full) ? filesize($full) === 0 : (is_dir($full) && listNames($full) === []));
                    $add('required', $found && !$empty ? 'pass' : 'fail', "$path " . (!$found ? 'is missing.' : ($empty ? 'is present but empty.' : 'is present.')));
                }
            }

            if (isset($options['maxAgeDays'])) {
                $made = self::timeFromName(basename($archive));
                if ($made === null) {
                    $add('age', 'fail', 'The file name has no cPanel backup date, so the age cannot be checked.');
                } else {
                    $days = (($options['now'] ?? time()) - $made) / 86400;
                    if ($days < -1) {
                        // Up to a day ahead is allowed: the name may use another time zone than this computer.
                        $add('age', 'fail', sprintf('The date in the file name is in the future (%.1f days ahead).', -$days));
                    } else {
                        $add('age', $days <= $options['maxAgeDays'] ? 'pass' : 'fail',
                            sprintf('Made %.1f days ago (limit %s).', max(0.0, $days), $options['maxAgeDays']));
                    }
                }
            }
        } finally {
            if (empty($options['keep'])) {
                removeTree($root);
            }
        }

        $statuses = array_column($checks, 'status');
        $passed = !in_array('fail', $statuses, true) && (empty($options['strict']) || !in_array('warn', $statuses, true));
        return [
            'archive' => basename($archive),
            'sha256' => hashFile($archive),
            'passed' => $passed,
            'checks' => $checks,
            'databases' => $databases,
            'unpacked_to' => empty($options['keep']) ? null : $root,
        ];
    }
}
