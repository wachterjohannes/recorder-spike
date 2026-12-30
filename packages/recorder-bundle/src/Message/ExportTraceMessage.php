<?php

declare(strict_types=1);

namespace Recorder\Bundle\Message;

/**
 * Carries the id, not the trace: a trace at level full can be several hundred kilobytes. The handler reads it from the store.
 */
final class ExportTraceMessage
{
    public function __construct(public readonly string $traceId)
    {
    }
}
