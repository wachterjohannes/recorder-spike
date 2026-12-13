<?php

declare(strict_types=1);

namespace Recorder;

final class Span implements SpanInterface
{
    /** @var array<string, string|int|float|bool|null> */
    private array $attributes;
    private int $endHr = 0;
    private bool $error = false;
    private ?string $errorMessage = null;
    private bool $unclosed = false;

    /**
     * @param array<string, string|int|float|bool|null> $attributes
     */
    public function __construct(
        private readonly Recorder $recorder,
        public readonly string $spanId,
        public readonly ?string $parentId,
        private string $name,
        public readonly SpanKind $kind,
        public readonly int $startHr,
        array $attributes = [],
    ) {
        $this->attributes = $attributes;
    }

    public function setAttribute(string $key, string|int|float|bool|null $value): static
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    public function setAttributes(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $value;
        }

        return $this;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * @param bool $withMessage false for exceptions whose message can carry data values (database drivers)
     * @param bool $withTrace   the stack trace is kept on one span per trace, never on every failing query
     */
    public function recordException(\Throwable $exception, bool $withMessage = true, bool $withTrace = true): static
    {
        $this->error = true;
        $this->attributes['exception.type'] = $exception::class;
        if ($withMessage) {
            $this->errorMessage = $exception->getMessage();
            $this->attributes['exception.message'] = $exception->getMessage();
        }
        $this->attributes['code.file.path'] = $exception->getFile();
        $this->attributes['code.line.number'] = $exception->getLine();
        if ($withTrace) {
            $this->attributes['exception.stacktrace'] = self::safeTrace($exception);
        }

        return $this;
    }

    /**
     * Frames without arguments, whatever zend.exception_ignore_args says. Capped at 30 frames.
     */
    private static function safeTrace(\Throwable $exception): string
    {
        $lines = [];
        foreach (\array_slice($exception->getTrace(), 0, 30) as $i => $frame) {
            $lines[] = \sprintf('#%d %s(%d): %s%s%s()', $i, $frame['file'] ?? '[internal]', $frame['line'] ?? 0, $frame['class'] ?? '', $frame['type'] ?? '', $frame['function']);
        }

        return implode("\n", $lines);
    }

    public function setError(?string $message = null): static
    {
        $this->error = true;
        $this->errorMessage = $message ?? $this->errorMessage;

        return $this;
    }

    public function end(): void
    {
        if (0 !== $this->endHr) {
            return;
        }
        $this->endHr = hrtime(true);
        $this->recorder->spanEnded($this);
    }

    /**
     * @return array<string, string|int|float|bool|null>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * Duration so far, also for a span that is still open.
     */
    public function elapsedNs(): int
    {
        return (0 === $this->endHr ? (int) hrtime(true) : $this->endHr) - $this->startHr;
    }

    public function isError(): bool
    {
        return $this->error;
    }

    public function isEnded(): bool
    {
        return 0 !== $this->endHr;
    }

    /**
     * @internal closes a span that nobody ended
     */
    public function closeUnclosed(int $nowHr): void
    {
        $this->endHr = $nowHr;
        $this->unclosed = true;
    }

    public function durationNs(): int
    {
        return $this->endHr - $this->startHr;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(int $traceStartUnixNano, int $traceStartHr): array
    {
        $attributes = $this->attributes;
        if ($this->unclosed) {
            $attributes['recorder.unclosed'] = true;
        }
        $data = [
            'spanId' => $this->spanId,
            'parentId' => $this->parentId,
            'name' => $this->name,
            'kind' => $this->kind->value,
            'start' => $traceStartUnixNano + ($this->startHr - $traceStartHr),
            'duration' => $this->endHr - $this->startHr,
            'status' => $this->error ? 'error' : 'ok',
            'attributes' => $attributes,
        ];
        if (null !== $this->errorMessage) {
            $data['statusMessage'] = $this->errorMessage;
        }

        return $data;
    }
}
