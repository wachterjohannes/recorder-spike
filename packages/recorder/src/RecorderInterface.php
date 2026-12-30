<?php

declare(strict_types=1);

namespace Recorder;

interface RecorderInterface
{
    public function isRecording(): bool;

    public function level(): Level;

    /**
     * Id of the running trace, 32 hex characters. Null when nothing records.
     */
    public function traceId(): ?string;

    /**
     * @param array<string, string|int|float|bool|null> $attributes
     */
    public function startTrace(string $type, string $name, array $attributes = []): SpanInterface;

    /**
     * @param array<string, string|int|float|bool|null> $attributes
     */
    public function startSpan(string $name, SpanKind $kind = SpanKind::Internal, array $attributes = []): SpanInterface;

    /**
     * A span that does not become the parent of later spans. For work that overlaps, such as concurrent HTTP calls.
     * The parent is the span that is current when this is called.
     *
     * @param array<string, string|int|float|bool|null> $attributes
     */
    public function startDetachedSpan(string $name, SpanKind $kind = SpanKind::Internal, array $attributes = []): SpanInterface;

    /**
     * State that is not a duration: form, security, a serialized collector.
     *
     * @param array<string, mixed> $data
     */
    public function addSnapshot(string $type, array $data, ?string $spanId = null): void;

    /**
     * Spans of the running trace, in start order. Empty when nothing records.
     *
     * @return list<Span>
     */
    public function spans(): array;

    /**
     * Ends the running trace and returns it. Null when no trace is running.
     */
    public function finish(): ?Trace;
}
