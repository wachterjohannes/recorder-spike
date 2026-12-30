<?php

declare(strict_types=1);

namespace Recorder\Bundle\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Travels with a message, so the trace of the worker can point back at the span that dispatched it.
 */
final class TraceLinkStamp implements StampInterface
{
    public function __construct(public readonly string $traceId, public readonly string $spanId)
    {
    }
}
