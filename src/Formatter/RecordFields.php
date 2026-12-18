<?php

declare(strict_types=1);

namespace Solo\Logger\Formatter;

use Solo\Logger\Context\ContextNormalizer;
use Solo\Logger\Context\MessageContext;
use Solo\Logger\LogRecord;

/** @internal Field preparation shared by the built-in formatters. */
final readonly class RecordFields
{
    private ContextNormalizer $normalizer;

    public function __construct(?string $dateFormat, ?ContextNormalizer $normalizer)
    {
        $normalizer ??= new ContextNormalizer();
        $this->normalizer = $dateFormat === null ? $normalizer : $normalizer->withDateFormat($dateFormat);
    }

    public function dateFormat(): string
    {
        return $this->normalizer->dateFormat;
    }

    /** @return array<array-key, mixed> */
    public function context(LogRecord $record): array
    {
        return $this->normalizer->normalize($record->context);
    }

    /**
     * @param array<array-key, mixed> $context
     * @return array<string, string>
     */
    public function metadata(LogRecord $record, array $context): array
    {
        $fields = ['time' => $record->time->format($this->normalizer->dateFormat), 'level' => $record->level];
        if ($record->channel !== null) {
            $fields['channel'] = $record->channel;
        }
        $fields['message'] = $this->message($record, $context);
        return $fields;
    }

    /** @param array<array-key, mixed> $context the normalized context, if the format writes it */
    public function message(LogRecord $record, array $context): string
    {
        $values = [];
        if ($record->context !== [] && str_contains($record->message, '{')) {
            $values = $context === [] ? $record->context : MessageContext::pair($record->context, $context);
        }
        return $this->normalizer->interpolate($record->message, $values);
    }
}
