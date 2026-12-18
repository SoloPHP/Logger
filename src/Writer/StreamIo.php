<?php

declare(strict_types=1);

namespace Solo\Logger\Writer;

/** @internal Low-level file and stream operations. */
final class StreamIo
{
    /** @param array<int|string, int> $entry an lstat() result */
    public static function isRegularFile(array $entry): bool
    {
        return ($entry['mode'] & 0170000) === 0100000;
    }

    /**
     * Write all of $data, then flush it to the operating system.
     *
     * @param resource $stream
     * @throws WriteException
     */
    public static function writeAll($stream, string $data, string $name): void
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = @fwrite($stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new WriteException(sprintf('Unable to write to "%s".', $name));
            }
            $offset += $written;
        }
        if (!fflush($stream)) {
            throw new WriteException(sprintf('Unable to flush "%s".', $name));
        }
    }
}
