<?php

declare(strict_types=1);

namespace Recorder;

interface RecorderInterface
{
    public function isRecording(): bool;

    public function level(): Level;

    /**
     * @param array<string, string|int|float|bool|null> $attributes
     */
    public function startTrace(string $type, string $name, array $attributes = []): SpanInterface;

    /**
     * @param array<string, string|int|float|bool|null> $attributes
     */
    public function startSpan(string $name, SpanKind $kind = SpanKind::Internal, array $attributes = []): SpanInterface;

    /**
     * Ends the running trace and returns it. Null when no trace is running.
     */
    public function finish(): ?Trace;
}
