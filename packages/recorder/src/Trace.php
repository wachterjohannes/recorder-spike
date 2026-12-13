<?php

declare(strict_types=1);

namespace Recorder;

/**
 * Finished trace. toArray() is the storage format (version 1).
 */
final class Trace
{
    public const FORMAT_VERSION = 1;

    /**
     * @param list<Span>                                                             $spans
     * @param array<string, mixed>                                                   $resource
     * @param list<array{type: string, data: array<string, mixed>, spanId: ?string}> $snapshots
     */
    public function __construct(
        public readonly string $traceId,
        public readonly string $type,
        public readonly int $startUnixNano,
        public readonly int $startHr,
        public readonly int $durationNs,
        public readonly Level $level,
        public readonly array $resource,
        public readonly array $spans,
        public readonly int $droppedSpans,
        public readonly bool $error,
        public readonly array $snapshots = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $spans = [];
        foreach ($this->spans as $span) {
            $spans[] = $span->toArray($this->startUnixNano, $this->startHr);
        }

        return [
            'version' => self::FORMAT_VERSION,
            'traceId' => $this->traceId,
            'type' => $this->type,
            'start' => $this->startUnixNano,
            'duration' => $this->durationNs,
            'status' => $this->error ? 'error' : 'ok',
            'level' => $this->level->value,
            'resource' => $this->resource,
            'droppedSpans' => $this->droppedSpans,
            'spans' => $spans,
            'snapshots' => $this->snapshots,
        ];
    }
}
