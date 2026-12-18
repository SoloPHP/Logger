<?php

declare(strict_types=1);

namespace Solo\Logger\Tests\Fixtures;

enum Status: string
{
    case Active = 'active';
    case Invalid = "\xB1";
}
