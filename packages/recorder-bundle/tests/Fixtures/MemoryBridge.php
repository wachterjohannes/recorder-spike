<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests\Fixtures;

use Recorder\Export\ExporterFactoryInterface;
use Recorder\Export\ExporterInterface;
use Recorder\Store\Criteria;
use Recorder\Store\StoreFactoryInterface;
use Recorder\Store\StoreInterface;
use Recorder\Trace;

/**
 * What a third package would bring: a store and an exporter for "memory://", known to Recorder only through its factories.
 */
final class MemoryBridge implements StoreFactoryInterface, ExporterFactoryInterface, StoreInterface, ExporterInterface
{
    /** @var array<string, array<string, mixed>> */
    public static array $stored = [];
    /** @var list<array<string, mixed>> */
    public static array $exported = [];

    public function supports(#[\SensitiveParameter] string $dsn): bool
    {
        return str_starts_with($dsn, 'memory://');
    }

    public function createStore(#[\SensitiveParameter] string $dsn): StoreInterface
    {
        return $this;
    }

    public function createExporter(#[\SensitiveParameter] string $dsn): ExporterInterface
    {
        return $this;
    }

    public function write(Trace $trace): void
    {
        self::$stored[$trace->traceId] = $trace->toArray();
    }

    public function find(Criteria $criteria): array
    {
        return [];
    }

    public function read(string $traceId): ?array
    {
        return self::$stored[$traceId] ?? null;
    }

    public function purge(): void
    {
        self::$stored = [];
    }

    public function export(array $traces): void
    {
        array_push(self::$exported, ...$traces);
    }
}
