<?php

declare(strict_types=1);

namespace Recorder;

final class NullSpan implements SpanInterface
{
    public function setAttribute(string $key, string|int|float|bool|null $value): static
    {
        return $this;
    }

    public function setAttributes(array $attributes): static
    {
        return $this;
    }

    public function setName(string $name): static
    {
        return $this;
    }

    public function recordException(\Throwable $exception, bool $withMessage = true, bool $withTrace = true): static
    {
        return $this;
    }

    public function setError(?string $message = null): static
    {
        return $this;
    }

    public function end(): void
    {
    }
}
