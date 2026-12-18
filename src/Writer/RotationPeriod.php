<?php

declare(strict_types=1);

namespace Solo\Logger\Writer;

use DateTimeImmutable;
use Solo\Logger\Rotation\RotationOptions;
use Solo\Logger\Rotation\Schedule;

/** @internal The active file's rotation period, shared by all writers through the locked stream. */
final readonly class RotationPeriod
{
    public function __construct(private string $path, private RotationOptions $options)
    {
    }

    /**
     * Restarting a period truncates the lock file. It must not share another file's contents.
     *
     * @param array<int|string, int> $lockStat
     */
    public function assertOwnLockFile(array $lockStat): void
    {
        if ($lockStat['nlink'] > 1) {
            throw new WriteException(sprintf('Refusing a hard-linked lock file for "%s".', $this->path));
        }
    }

    /**
     * Whether the period of the active file is over. A file without a valid period starts one here.
     *
     * @param resource $lock
     * @param array<int|string, int> $stat
     */
    public function isDue($lock, array $stat, DateTimeImmutable $now): bool
    {
        $state = [];
        if ($stat['size'] > 0) {
            $contents = @fread($lock, 4096);
            if ($contents === false) {
                throw new WriteException(sprintf('Unable to read rotation state for "%s".', $this->path));
            }
            $decoded = json_decode($contents, true);
            if (is_array($decoded)) {
                $state = $decoded;
            }
        }

        // Older lock files record whole seconds only.
        $micros = $state['microseconds'] ?? 0;
        if (
            ($state['dev'] ?? null) !== $stat['dev'] || ($state['ino'] ?? null) !== $stat['ino']
            || !is_int($state['startedAt'] ?? null) || !is_int($micros) || $micros < 0 || $micros > 999999
        ) {
            $this->restart($lock, $stat, $now);
            return false;
        }

        $schedule = $this->options->schedule;
        if ($schedule !== null) {
            $start = $now->setTimestamp($state['startedAt']);
            return self::calendarPeriod($schedule, $start) !== self::calendarPeriod($schedule, $now);
        }

        $elapsed = $now->getTimestamp() - $state['startedAt'];
        $interval = $this->options->intervalSeconds;
        return $interval !== null
            && ($elapsed > $interval || ($elapsed === $interval && (int) $now->format('u') >= $micros));
    }

    private static function calendarPeriod(Schedule $schedule, DateTimeImmutable $time): string
    {
        return $time->format(match ($schedule) {
            // The offset makes the hour that repeats when daylight saving time ends a period of its own.
            Schedule::Hourly => 'Y-m-d H O',
            Schedule::Daily => 'Y-m-d',
            Schedule::Weekly => 'o-W',
            Schedule::Monthly => 'Y-m',
        });
    }

    /**
     * @param resource $lock
     * @param array<int|string, int> $stat
     */
    public function restart($lock, array $stat, DateTimeImmutable $now): void
    {
        $data = json_encode([
            'dev' => $stat['dev'],
            'ino' => $stat['ino'],
            'startedAt' => $now->getTimestamp(),
            'microseconds' => (int) $now->format('u'),
        ], JSON_THROW_ON_ERROR);
        if (!@rewind($lock) || !@ftruncate($lock, 0)) {
            throw new WriteException(sprintf('Unable to reset rotation state for "%s".', $this->path));
        }
        StreamIo::writeAll($lock, $data, $this->path . '.lock');
    }
}
