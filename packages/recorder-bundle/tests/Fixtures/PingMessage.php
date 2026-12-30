<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests\Fixtures;

final class PingMessage
{
    public function __construct(public readonly string $text = 'ping', public readonly bool $fail = false)
    {
    }
}
