<?php

declare(strict_types=1);

namespace Recorder\Finding;

/**
 * Derived findings, computed when a trace is read.
 */
final class FindingsDetector
{
    public function __construct(
        private readonly int $nPlusOneThreshold = 5,
        private readonly int $slowestLimit = 3,
    ) {
    }

    /**
     * @param array<string, mixed> $trace
     *
     * @return list<array<string, mixed>>
     */
    public function detect(array $trace): array
    {
        $findings = [];
        $groups = [];
        $root = $trace['spans'][0]['attributes'] ?? [];
        foreach ($trace['spans'] as $span) {
            $sql = $span['attributes']['db.query.text'] ?? null;
            if (!\is_string($sql)) {
                continue;
            }
            $select = 'SELECT' === ($span['attributes']['db.operation.name'] ?? (1 === preg_match('/^\s*\(?\s*([A-Za-z]+)/', $sql, $m) ? strtoupper($m[1]) : ''));
            $key = ($select ? 's' : 'w').'|'.($span['parentId'] ?? '').'|'.SqlNormalizer::normalize($sql);
            $groups[$key][] = $span;
        }
        $names = [];
        foreach ($trace['spans'] as $span) {
            $names[$span['spanId']] = $span['name'];
        }
        foreach ($groups as $key => $spans) {
            if (\count($spans) < $this->nPlusOneThreshold) {
                continue;
            }
            $caller = null;
            foreach ($spans as $span) {
                if (isset($span['attributes']['code.function.name'])) {
                    $caller = array_filter([
                        'code.function.name' => $span['attributes']['code.function.name'],
                        'code.file.path' => $span['attributes']['code.file.path'] ?? null,
                        'code.line.number' => $span['attributes']['code.line.number'] ?? null,
                    ], static fn (mixed $v): bool => null !== $v);
                    break;
                }
            }
            $parentId = $spans[0]['parentId'] ?? null;
            [$kind, , $normalized] = explode('|', $key, 3);
            $findings[] = [
                'type' => 's' === $kind ? 'n_plus_one' : 'repeated_write',
                'repetitions' => \count($spans),
                'query' => $normalized,
                'total_duration_ms' => round(array_sum(array_column($spans, 'duration')) / 1e6, 3),
                'parent_span' => $parentId,
                'parent_name' => null !== $parentId ? ($names[$parentId] ?? null) : null,
                'controller' => $root['code.function.name'] ?? null,
                'caller' => $caller,
                'span_ids' => \array_slice(array_column($spans, 'spanId'), 0, 3),
                'hint' => 's' === $kind
                    ? 'The same SELECT runs '.\count($spans).' times under one parent. Load the rows in one query (join or IN) instead of one query per row.'
                    : 'The same write runs '.\count($spans).' times under one parent. A batch insert or update may be cheaper.',
            ];
        }
        usort($findings, static fn (array $a, array $b): int => [$a['type'], $b['total_duration_ms']] <=> [$b['type'], $a['total_duration_ms']]);

        $calls = [];
        foreach ($trace['spans'] as $span) {
            $fingerprint = $span['attributes']['recorder.http.fingerprint'] ?? null;
            if (\is_string($fingerprint)) {
                $calls[$fingerprint][] = $span;
            }
        }
        foreach ($calls as $spans) {
            if (\count($spans) >= 2) {
                $findings[] = [
                    'type' => 'duplicate_http',
                    'repetitions' => \count($spans),
                    'request' => ($spans[0]['attributes']['http.request.method'] ?? '?').' '.($spans[0]['attributes']['server.address'] ?? '?'),
                    'total_duration_ms' => round(array_sum(array_column($spans, 'duration')) / 1e6, 3),
                    'span_ids' => \array_slice(array_column($spans, 'spanId'), 0, 3),
                    'hint' => 'The same outgoing request ran '.\count($spans).' times in one trace. Reuse the first response.',
                ];
            }
        }

        $slowest = $this->slowest($trace);
        if ([] !== $slowest) {
            $findings[] = ['type' => 'slowest_spans', 'spans' => $slowest];
        }

        return $findings;
    }

    /**
     * @param array<string, mixed> $trace
     *
     * @return list<array<string, mixed>>
     */
    private function slowest(array $trace): array
    {
        $childTime = [];
        foreach ($trace['spans'] as $span) {
            if (null !== $span['parentId']) {
                $childTime[$span['parentId']] = ($childTime[$span['parentId']] ?? 0) + $span['duration'];
            }
        }
        $own = [];
        foreach ($trace['spans'] as $span) {
            $own[] = [
                'spanId' => $span['spanId'],
                'name' => $span['name'],
                'own_duration_ms' => round(max(0, $span['duration'] - ($childTime[$span['spanId']] ?? 0)) / 1e6, 3),
            ];
        }
        usort($own, static fn (array $a, array $b): int => $b['own_duration_ms'] <=> $a['own_duration_ms']);

        return \array_slice($own, 0, $this->slowestLimit);
    }
}
