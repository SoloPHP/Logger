<?php

declare(strict_types=1);

namespace Solo\Logger\Writer;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Solo\Logger\Clock\SystemClock;
use Solo\Logger\Rotation\RotationOptions;

/**
 * Local file output. All cooperating writers must use the same path and rotation options.
 * The persistent .lock file owns both the lock and the start of the active rotation period.
 */
final readonly class FileWriter implements WriterInterface
{
    private string $path;
    private ?RotationPeriod $period;
    private LogArchives $archives;

    /**
     * @param int $directoryPermissions the mode of the directories it creates, minus the umask; the owner keeps
     *                                  read, write and search
     * @param int|null $filePermissions the mode of the log and lock files it creates, minus the umask; the owner
     *                                  keeps read and write; null leaves it to the umask
     */
    public function __construct(
        string $path,
        private RotationOptions $rotation = new RotationOptions(),
        private ClockInterface $clock = new SystemClock(),
        private int $directoryPermissions = 0755,
        private ?int $filePermissions = null,
    ) {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')) {
            throw new \InvalidArgumentException('A non-empty local log file path is required.');
        }
        if (
            in_array(basename($path), ['.', '..'], true)
            || in_array(substr($path, -1), ['/', DIRECTORY_SEPARATOR], true)
        ) {
            throw new \InvalidArgumentException('The log path must name a file.');
        }
        // The writer must keep working: it lists, renames and creates in the directory, and reopens both files.
        $modes = ['Directory' => [$directoryPermissions, 0700], 'File' => [$filePermissions, 0600]];
        foreach ($modes as $kind => [$mode, $owner]) {
            if ($mode !== null && ($mode < 0 || $mode > 0777 || ($mode & $owner) !== $owner)) {
                throw new \InvalidArgumentException(sprintf(
                    '%s permissions must be between 0000 and 0777 and include %04o for the owner.',
                    $kind,
                    $owner,
                ));
            }
        }

        $absolute = DIRECTORY_SEPARATOR === '\\'
            ? preg_match('~^(?:[A-Za-z]:)?[\\\\/]~', $path) === 1
            : str_starts_with($path, '/');
        $cwd = $absolute ? null : getcwd();
        if ($cwd === false) {
            throw new \RuntimeException('Unable to resolve the current directory.');
        }
        $this->path = $absolute ? $path : $cwd . DIRECTORY_SEPARATOR . $path;
        $this->period = $rotation->schedule !== null || $rotation->intervalSeconds !== null
            ? new RotationPeriod($this->path, $rotation)
            : null;
        $this->archives = new LogArchives($this->path, $rotation->maxFiles);
    }

    #[\Override]
    public function write(string $record): void
    {
        $this->ensureDirectory();
        [$lock, $stat] = $this->open($this->path . '.lock', 'c+b', 'lock file');

        try {
            $this->period?->assertOwnLockFile($stat);
            if (!flock($lock, LOCK_EX)) {
                throw new WriteException(sprintf('Unable to lock "%s".', $this->path));
            }
            $this->writeLocked($lock, $record . "\n");
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function ensureDirectory(): void
    {
        $directory = dirname($this->path);
        clearstatcache();
        if (!is_dir($directory) && !@mkdir($directory, $this->directoryPermissions, true) && !is_dir($directory)) {
            throw new WriteException(sprintf('Unable to create log directory "%s".', $directory));
        }
    }

    /** @param resource $lock */
    private function writeLocked($lock, string $data): void
    {
        [$stream, $stat] = $this->open($this->path, 'ab', 'log file');
        $now = null;
        $archives = null;
        $rotationFailure = null;
        try {
            try {
                $now = $this->rotationTime($lock, $stat, strlen($data));
                if ($now !== null) {
                    fclose($stream);
                    $stream = null;
                    $archives = $this->archives->rotate($now);
                }
            } catch (WriteException $failure) {
                // Report the failure after appending to the still-active file.
                $rotationFailure = $failure;
            }
            if ($stream === null) {
                [$stream, $stat] = $this->open($this->path, 'ab', 'log file');
            }
            StreamIo::writeAll($stream, $data, $this->path);
        } finally {
            if ($stream !== null) {
                fclose($stream);
            }
        }

        if ($rotationFailure !== null) {
            throw $rotationFailure;
        }
        if ($now !== null && $archives !== null) {
            $this->period?->restart($lock, $stat, $now);
            $this->archives->prune($archives);
        }
    }

    /**
     * @param resource $lock
     * @param array<int|string, int> $stat
     */
    private function rotationTime($lock, array $stat, int $bytes): ?DateTimeImmutable
    {
        // Keep an oversized record intact. Never rotate an empty file.
        $limit = $this->rotation->maxBytes;
        if ($limit !== null && $stat['size'] > 0 && $bytes > $limit - $stat['size']) {
            return $this->clock->now();
        }
        if ($this->period === null) {
            return null;
        }
        $now = $this->clock->now();
        return $this->period->isDue($lock, $stat, $now) ? $now : null;
    }

    /**
     * Open a regular file, never through a symlink: the writer must not append to, or truncate, what a link points
     * to. PHP cannot open without following links, so the entry is checked before fopen(), and the opened file must
     * be that entry, or the file fopen() created.
     *
     * @return array{resource, array<int|string, int>} the stream and its fstat()
     */
    private function open(string $path, string $mode, string $kind): array
    {
        clearstatcache();
        $entry = @lstat($path);
        if ($entry !== false && !StreamIo::isRegularFile($entry)) {
            throw new WriteException(sprintf('Expected a regular %s at "%s".', $kind, $path));
        }
        $stream = @fopen($path, $mode);
        if ($stream === false) {
            throw new WriteException(sprintf('Unable to open %s "%s".', $kind, $path));
        }
        $opened = fstat($stream);
        if ($opened === false || !self::isSameFile($opened, $entry ?: @lstat($path))) {
            fclose($stream);
            throw new WriteException(sprintf('Expected a regular %s at "%s".', $kind, $path));
        }
        // Only a file created here gets the configured mode; an existing one keeps the mode it has. The new file
        // already carries the umask, so narrowing its mode applies it without umask(), which briefly changes the
        // umask of the whole process, other threads included. A filesystem without POSIX modes has none to set.
        if ($entry === false && $this->filePermissions !== null) {
            @chmod($path, $this->filePermissions & $opened['mode'] & 0777);
        }
        return [$stream, $opened];
    }

    /**
     * @param array<int|string, int> $opened
     * @param array<int|string, int>|false $entry
     */
    private static function isSameFile(array $opened, array|false $entry): bool
    {
        return $entry !== false && $entry['dev'] === $opened['dev'] && $entry['ino'] === $opened['ino'];
    }
}
