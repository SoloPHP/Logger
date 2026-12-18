<?php

declare(strict_types=1);

namespace Solo\Logger\Writer;

use DateTimeImmutable;

/**
 * @internal The archives of one log file. Call under the writer's lock; prune only after the new record is written.
 * @phpstan-type Archive array{path: string, time: DateTimeImmutable, sequence: int}
 */
final readonly class LogArchives
{
    private const string ARCHIVE_DATE_FORMAT = 'Y-m-d_H-i-s.uO';

    public function __construct(private string $path, private ?int $maxFiles)
    {
    }

    /** @return list<Archive> the archives retention counts, the new one included */
    public function rotate(DateTimeImmutable $now): array
    {
        // Only retention reads the archives: it orders those of one microsecond by sequence, which must grow
        // past pruned gaps. Without retention, probing for a free name keeps every name unique.
        $archives = $this->maxFiles === null ? [] : $this->listArchives();
        $sequence = 0;
        foreach ($archives as $archive) {
            if ($archive['time'] == $now) {
                $sequence = max($sequence, $archive['sequence'] + 1);
            }
        }
        $stamp = $now->format(self::ARCHIVE_DATE_FORMAT);
        $target = $this->path . '.' . $stamp . '.' . $sequence;
        while (@lstat($target) !== false) {
            $target = $this->path . '.' . $stamp . '.' . ++$sequence;
        }

        if (!@rename($this->path, $target)) {
            throw new WriteException(sprintf('Unable to rotate "%s" to "%s".', $this->path, $target));
        }
        $archives[] = ['path' => $target, 'time' => $now, 'sequence' => $sequence];
        return $archives;
    }

    /** @param list<Archive> $archives what rotate() returned */
    public function prune(array $archives): void
    {
        if ($this->maxFiles === null || count($archives) <= $this->maxFiles) {
            return;
        }
        usort($archives, static fn(array $a, array $b): int =>
            ($a['time'] <=> $b['time']) ?: ($a['sequence'] <=> $b['sequence']));
        foreach (array_slice($archives, 0, count($archives) - $this->maxFiles) as $archive) {
            if (!@unlink($archive['path'])) {
                throw new WriteException(sprintf('Unable to remove log archive "%s".', $archive['path']));
            }
        }
    }

    /** @return list<Archive> */
    private function listArchives(): array
    {
        $directory = dirname($this->path);
        $entries = @scandir($directory, SCANDIR_SORT_NONE);
        if ($entries === false) {
            throw new WriteException(sprintf('Unable to list log directory "%s".', $directory));
        }
        // The stamp is validated by parsing it back below, so ARCHIVE_DATE_FORMAT stays its only definition.
        $pattern = '~\A' . preg_quote(basename($this->path), '~') . '\.(.+)\.(0|[1-9]\d*)\z~';
        $archives = [];
        foreach ($entries as $name) {
            if (preg_match($pattern, $name, $matches) !== 1) {
                continue;
            }
            [, $stamp, $sequence] = $matches;
            $time = DateTimeImmutable::createFromFormat('!' . self::ARCHIVE_DATE_FORMAT, $stamp);
            if ($time === false || $time->format(self::ARCHIVE_DATE_FORMAT) !== $stamp) {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            $entry = @lstat($path);
            if ($entry !== false && StreamIo::isRegularFile($entry)) {
                $archives[] = ['path' => $path, 'time' => $time, 'sequence' => (int) $sequence];
            }
        }
        return $archives;
    }
}
