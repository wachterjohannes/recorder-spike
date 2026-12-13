<?php

declare(strict_types=1);

namespace Recorder;

interface SpanInterface
{
    public function setAttribute(string $key, string|int|float|bool|null $value): static;

    /**
     * @param array<string, string|int|float|bool|null> $attributes
     */
    public function setAttributes(array $attributes): static;

    public function setName(string $name): static;

    public function recordException(\Throwable $exception, bool $withMessage = true, bool $withTrace = true): static;

    public function setError(?string $message = null): static;

    public function end(): void;
}
