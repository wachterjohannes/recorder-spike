<?php

declare(strict_types=1);

namespace Recorder\Store;

use Recorder\Trace;

interface StoreInterface
{
    public function write(Trace $trace): void;

    /**
     * Summaries only, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function find(Criteria $criteria): array;

    /**
     * The full trace in storage format, or null.
     *
     * @return array<string, mixed>|null
     */
    public function read(string $traceId): ?array;

    /**
     * Removes every trace.
     */
    public function purge(): void;
}
