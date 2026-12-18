<?php

declare(strict_types=1);

namespace Solo\Logger\Formatter;

use Solo\Logger\Context\ContextNormalizer;
use Solo\Logger\LogRecord;

final readonly class JsonFormatter implements FormatterInterface
{
    private RecordFields $fields;

    /** @param string|null $dateFormat the format of every date written, the normalizer's when null */
    public function __construct(?string $dateFormat = null, ?ContextNormalizer $normalizer = null)
    {
        $this->fields = new RecordFields($dateFormat, $normalizer);
    }

    #[\Override]
    public function format(LogRecord $record): string
    {
        $context = $this->fields->context($record);
        $fields = $this->fields->metadata($record, $context);
        $fields['context'] = (object) $context;
        return ContextNormalizer::encode($fields);
    }
}
