<?php

declare(strict_types=1);

namespace Recorder;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps the running trace and the stack of open spans in memory.
 * No I/O happens here: the caller hands the finished trace to a store.
 */
final class Recorder implements RecorderInterface, ResetInterface
{
    private ?string $traceId = null;
    private string $type = '';
    private int $traceStartUnixNano = 0;
    private int $traceStartHr = 0;
    private ?Span $root = null;
    /** @var list<Span> */
    private array $spans = [];
    /** @var list<Span> */
    private array $stack = [];
    private int $dropped = 0;
    /** @var list<array{type: string, data: array<string, mixed>, spanId: ?string}> */
    private array $snapshots = [];
    private readonly NullSpan $nullSpan;

    /**
     * @param array<string, mixed> $resource
     */
    public function __construct(
        private readonly Level $level = Level::Minimal,
        private readonly int $maxSpans = 1000,
        private readonly array $resource = [],
    ) {
        $this->nullSpan = new NullSpan();
    }

    public function isRecording(): bool
    {
        return null !== $this->traceId;
    }

    public function level(): Level
    {
        return $this->level;
    }

    public function traceId(): ?string
    {
        return $this->traceId;
    }

    public function startTrace(string $type, string $name, array $attributes = []): SpanInterface
    {
        if (null !== $this->traceId) {
            $this->reset();
        }
        $this->traceId = bin2hex(random_bytes(16));
        $this->type = $type;
        $this->traceStartHr = hrtime(true);
        $this->traceStartUnixNano = (int) (microtime(true) * 1_000_000_000);
        $kind = match ($type) {
            'http' => SpanKind::Server,
            'messenger' => SpanKind::Consumer,
            default => SpanKind::Internal,
        };
        $this->root = $span = new Span($this, bin2hex(random_bytes(8)), null, $name, $kind, $this->traceStartHr, $attributes);
        $this->spans[] = $span;
        $this->stack[] = $span;

        return $span;
    }

    public function startSpan(string $name, SpanKind $kind = SpanKind::Internal, array $attributes = []): SpanInterface
    {
        if (null === $this->traceId) {
            return $this->nullSpan;
        }
        if (\count($this->spans) >= $this->maxSpans) {
            ++$this->dropped;

            return $this->nullSpan;
        }
        $parent = $this->stack[\count($this->stack) - 1] ?? null;
        $span = new Span($this, bin2hex(random_bytes(8)), $parent?->spanId, $name, $kind, hrtime(true), $attributes);
        $this->spans[] = $span;
        $this->stack[] = $span;

        return $span;
    }

    public function startDetachedSpan(string $name, SpanKind $kind = SpanKind::Internal, array $attributes = []): SpanInterface
    {
        if (null === $this->traceId) {
            return $this->nullSpan;
        }
        if (\count($this->spans) >= $this->maxSpans) {
            ++$this->dropped;

            return $this->nullSpan;
        }
        $parent = $this->stack[\count($this->stack) - 1] ?? null;
        $span = new Span($this, bin2hex(random_bytes(8)), $parent?->spanId, $name, $kind, hrtime(true), $attributes);
        $this->spans[] = $span;

        return $span;
    }

    public function addSnapshot(string $type, array $data, ?string $spanId = null): void
    {
        if (null === $this->traceId) {
            return;
        }
        $this->snapshots[] = ['type' => $type, 'data' => $data, 'spanId' => $spanId];
    }

    public function spans(): array
    {
        return $this->spans;
    }

    public function finish(): ?Trace
    {
        if (null === $this->traceId || null === $this->root) {
            return null;
        }
        $now = hrtime(true);
        // Spans that were never ended are closed here and marked.
        foreach ($this->spans as $span) {
            if (!$span->isEnded()) {
                $span->closeUnclosed($now);
            }
        }
        $error = false;
        foreach ($this->spans as $span) {
            if ($span->isError()) {
                $error = true;
                break;
            }
        }
        $trace = new Trace(
            $this->traceId,
            $this->type,
            $this->traceStartUnixNano,
            $this->traceStartHr,
            $this->root->durationNs(),
            $this->level,
            $this->resource,
            $this->spans,
            $this->dropped,
            $error,
            $this->snapshots,
        );
        $this->reset();

        return $trace;
    }

    public function reset(): void
    {
        $this->traceId = null;
        $this->root = null;
        $this->spans = [];
        $this->stack = [];
        $this->dropped = 0;
        $this->snapshots = [];
    }

    /**
     * @internal called by Span::end()
     */
    public function spanEnded(Span $span): void
    {
        $last = \count($this->stack) - 1;
        if ($last >= 0 && $this->stack[$last] === $span) {
            array_pop($this->stack);

            return;
        }
        // A span ended out of order: drop it and everything opened after it.
        $index = array_search($span, $this->stack, true);
        if (false !== $index) {
            array_splice($this->stack, $index);
        }
    }
}
