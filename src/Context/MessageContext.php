<?php

declare(strict_types=1);

namespace Solo\Logger\Context;

/** @internal A formatter's view of one record, retaining both arrays without merging them. */
final readonly class MessageContext
{
    public const string ITEM_LIMIT = '[item limit]';

    /**
     * @param array<array-key, mixed> $original
     * @param array<array-key, mixed> $normalized
     */
    private function __construct(private array $original, private array $normalized)
    {
    }

    /**
     * Keep the two-argument interpolation API. Only the built-in formatters pass this private pair.
     *
     * @param array<array-key, mixed> $original
     * @param array<array-key, mixed> $normalized
     * @return array{self}
     */
    public static function pair(array $original, array $normalized): array
    {
        return [new self($original, $normalized)];
    }

    /**
     * @param array<array-key, mixed> $context
     * @return array{array<array-key, mixed>, array<array-key, mixed>}
     */
    public static function unpack(array $context): array
    {
        $pair = $context[0] ?? null;
        return $pair instanceof self && count($context) === 1
            ? [$pair->original, $pair->normalized]
            : [$context, []];
    }
}
