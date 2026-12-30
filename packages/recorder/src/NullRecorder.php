<?php

declare(strict_types=1);

namespace Recorder;

/**
 * Does nothing. Active when Recorder is switched off or an operation is not recorded.
 */
final class NullRecorder implements RecorderInterface
{
    private readonly NullSpan $span;

    public function __construct()
    {
        $this->span = new NullSpan();
    }

    public function isRecording(): bool
    {
        return false;
    }

    public function level(): Level
    {
        return Level::Minimal;
    }

    public function traceId(): ?string
    {
        return null;
    }

    public function startTrace(string $type, string $name, array $attributes = []): SpanInterface
    {
        return $this->span;
    }

    public function startSpan(string $name, SpanKind $kind = SpanKind::Internal, array $attributes = []): SpanInterface
    {
        return $this->span;
    }

    public function startDetachedSpan(string $name, SpanKind $kind = SpanKind::Internal, array $attributes = []): SpanInterface
    {
        return $this->span;
    }

    public function addSnapshot(string $type, array $data, ?string $spanId = null): void
    {
    }

    public function spans(): array
    {
        return [];
    }

    public function finish(): ?Trace
    {
        return null;
    }
}
