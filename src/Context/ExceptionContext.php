<?php

declare(strict_types=1);

namespace Solo\Logger\Context;

/** @internal Builds the exception fields without reading frame arguments or objects. */
final class ExceptionContext
{
    /** @return array<string, mixed> */
    public static function describe(\Throwable $exception, int $remaining): array
    {
        // All traces share one budget. Keep one extra entry per list so normalization can mark omissions.
        $frames = $remaining;
        $description = self::summarize($exception, $frames);
        // A flat chain keeps its depth independent of the number of causes.
        $chain = [];
        for ($previous = $exception->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            if (count($chain) > $remaining) {
                break;
            }
            $chain[] = self::summarize($previous, $frames);
        }
        if ($chain !== []) {
            $description['previous'] = $chain;
        }
        return $description;
    }

    /** @return array<string, mixed> */
    private static function summarize(\Throwable $exception, int &$frames): array
    {
        // A frame names the call and where it was made, never its arguments or object.
        $trace = [];
        foreach ($exception->getTrace() as $frame) {
            if ($frames === 0) {
                $trace[] = MessageContext::ITEM_LIMIT;
                break;
            }
            --$frames;
            $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
            $trace[] = isset($frame['file'])
                ? $frame['file'] . ':' . ($frame['line'] ?? 0) . ' ' . $call
                : '[internal] ' . $call;
        }
        return [
            'class' => get_debug_type($exception),
            'message' => $exception->getMessage(),
            'code' => $exception->getCode(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $trace,
        ];
    }
}
