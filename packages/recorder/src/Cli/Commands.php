<?php

declare(strict_types=1);

namespace Recorder\Cli;

use Recorder\Finding\FindingsDetector;
use Recorder\Reader\TraceView;
use Recorder\Store\Criteria;
use Recorder\Store\StoreInterface;

/**
 * The logic behind recorder:traces and recorder:trace. Shared by vendor/bin/recorder and the Symfony commands.
 */
final class Commands
{
    public function __construct(
        private readonly StoreInterface $store,
        private readonly FindingsDetector $findings = new FindingsDetector(),
    ) {
    }

    /**
     * @param array{type?: ?string, route?: ?string, status?: ?string, 'slower-than'?: ?string, since?: ?string, limit?: ?string, format?: ?string} $options
     */
    public function traces(array $options): string
    {
        $criteria = new Criteria(
            $options['type'] ?? null,
            $options['route'] ?? null,
            $options['status'] ?? null,
            isset($options['slower-than']) ? (float) $options['slower-than'] : null,
            isset($options['since']) ? new \DateTimeImmutable($options['since']) : null,
            (int) ($options['limit'] ?? 20),
        );
        $summaries = $this->store->find($criteria);
        if ('table' === ($options['format'] ?? 'json')) {
            $text = \sprintf("%-32s %-8s %-28s %10s %-6s %6s %5s\n", 'traceId', 'type', 'name', 'ms', 'status', 'spans', 'sql');
            foreach ($summaries as $s) {
                $text .= \sprintf("%-32s %-8s %-28s %10.2f %-6s %6d %5d\n", $s['traceId'], $s['type'], mb_substr((string) $s['name'], 0, 28), $s['duration_ms'], $s['status'], $s['span_count'], $s['db_query_count']);
            }

            return $text;
        }

        return self::json(['traces' => $summaries]);
    }

    /**
     * @param array{span?: ?string, format?: ?string} $options
     */
    public function trace(string $id, array $options): string
    {
        $trace = $this->store->read($id);
        if (null === $trace) {
            throw new \InvalidArgumentException(\sprintf('Trace "%s" not found.', $id));
        }
        if (isset($options['span'])) {
            $span = TraceView::span($trace, $options['span']);
            if (null === $span) {
                throw new \InvalidArgumentException(\sprintf('Span "%s" not found in trace.', $options['span']));
            }

            return self::json($span);
        }
        $findings = $this->findings->detect($trace);
        $tree = TraceView::tree($trace);
        if ('table' === ($options['format'] ?? 'json')) {
            $text = TraceView::renderTree($tree)."\nFindings:\n";
            foreach ($findings as $f) {
                if ('n_plus_one' === $f['type'] || 'repeated_write' === $f['type']) {
                    $text .= \sprintf("- %s: %d x %s (%.2f ms) in %s, called from %s\n", $f['type'], $f['repetitions'], $f['query'], $f['total_duration_ms'], $f['parent_name'] ?? '?', json_encode($f['caller']));
                } else {
                    $text .= '- slowest_spans: '.implode(', ', array_map(static fn (array $x): string => $x['name'].' '.$x['own_duration_ms'].' ms', $f['spans']))."\n";
                }
            }

            return $text;
        }
        $meta = array_diff_key($trace, ['spans' => 1, 'snapshots' => 1]);
        $meta['duration_ms'] = round($trace['duration'] / 1e6, 3);

        return self::json(['trace' => $meta, 'findings' => $findings, 'tree' => $tree]);
    }

    /**
     * @param array<mixed> $data
     */
    private static function json(array $data): string
    {
        return json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
    }
}
