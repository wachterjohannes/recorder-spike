<?php

declare(strict_types=1);

namespace Recorder\Bundle\Profiler;

use Recorder\RecorderInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

/**
 * Stage B for Doctrine: the data collector keeps its code and its template, only its source changes.
 * Instead of a second middleware that measures every query again, the holder reads the query spans.
 */
final class SpanDebugDataHolder extends DebugDataHolder
{
    /** @var list<array<string, mixed>>|null spans of a stored trace, used while a profile is rebuilt */
    private ?array $stored = null;

    /**
     * @param list<string> $connectionsWithBacktrace as DoctrineBundle's "profiling_collect_backtrace" decides
     */
    public function __construct(private readonly RecorderInterface $recorder, private readonly array $connectionsWithBacktrace = [])
    {
    }

    /**
     * @param list<array<string, mixed>>|null $spans
     */
    public function useStoredSpans(?array $spans): void
    {
        $this->stored = $spans;
    }

    public function addQuery(string $connectionName, \Symfony\Bridge\Doctrine\Middleware\Debug\Query $query): void
    {
        // The Recorder middleware is the only point that measures. Nothing is added from here.
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function getData(): array
    {
        if (null !== $this->stored) {
            $spans = $this->stored;
        } else {
            $spans = [];
            foreach ($this->recorder->spans() as $span) {
                $spans[] = ['attributes' => $span->attributes(), 'duration' => $span->elapsedNs()];
            }
        }

        $data = [];
        foreach ($spans as $span) {
            $attributes = $span['attributes'];
            if (!isset($attributes['db.query.text'])) {
                continue;
            }
            $params = [];
            $types = [];
            foreach ($attributes as $key => $value) {
                if (str_starts_with($key, 'db.query.parameter.')) {
                    $params[self::key(substr($key, 19))] = $value;
                } elseif (str_starts_with($key, 'recorder.db.parameter_type.')) {
                    $types[self::key(substr($key, 27))] = \constant(\Doctrine\DBAL\ParameterType::class.'::'.$value);
                }
            }
            $query = [
                'sql' => $attributes['db.query.text'],
                'params' => $params,
                'types' => $types,
                'executionMS' => $span['duration'] / 1e9,
                'ranOnPrimary' => true,
            ];
            $connection = (string) ($attributes['recorder.db.connection'] ?? 'default');
            if (\in_array($connection, $this->connectionsWithBacktrace, true) && isset($attributes['recorder.db.backtrace']) && \is_string($attributes['recorder.db.backtrace'])) {
                $query['backtrace'] = json_decode($attributes['recorder.db.backtrace'], true) ?: [];
            }
            $data[$connection][] = $query;
        }

        return $data;
    }

    public function reset(): void
    {
    }

    /**
     * DBAL counts positional parameters from 1. The profiler's Query class starts at 0, and the panel shows it that way.
     */
    private static function key(string $key): int|string
    {
        return ctype_digit($key) ? (int) $key - 1 : $key;
    }
}
