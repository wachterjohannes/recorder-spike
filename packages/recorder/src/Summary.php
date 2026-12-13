<?php

declare(strict_types=1);

namespace Recorder;

/**
 * Builds the compact summary of a trace in storage format.
 */
final class Summary
{
    /**
     * @param array<string, mixed> $trace
     *
     * @return array<string, mixed>
     */
    public static function of(array $trace): array
    {
        $root = $trace['spans'][0] ?? [];
        $attrs = $root['attributes'] ?? [];
        $queries = 0;
        foreach ($trace['spans'] as $span) {
            if (isset($span['attributes']['db.query.text'])) {
                ++$queries;
            }
        }

        $profile = null;
        foreach ($trace['snapshots'] ?? [] as $snapshot) {
            if ('profile' === $snapshot['type']) {
                $profile = $snapshot['data'];
                break;
            }
        }
        $summary = [
            'traceId' => $trace['traceId'],
            'type' => $trace['type'],
            'name' => $root['name'] ?? '',
            'route' => $attrs['http.route'] ?? $attrs['symfony.route.name'] ?? null,
            'start' => gmdate('Y-m-d\TH:i:s', intdiv($trace['start'], 1_000_000_000)).'Z',
            'duration_ms' => round($trace['duration'] / 1e6, 3),
            'status' => $trace['status'],
            'http_status' => $attrs['http.response.status_code'] ?? null,
            'span_count' => \count($trace['spans']),
            'db_query_count' => $queries,
        ];
        if (null !== $profile) {
            $summary['profile'] = $profile;
        }

        return $summary;
    }
}
