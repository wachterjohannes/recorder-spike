<?php

declare(strict_types=1);

// Bytes per span held by Recorder, and JSON bytes per span.
// Run: php -n -c bench/php.ini bench/memory-per-span.php

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/benchmarks/bench-support.php';

use Recorder\Recorder;
use Recorder\SpanKind;

gc_disable();

$result = [];
foreach ([1000, 10000] as $n) {
    gc_collect_cycles();
    $before = memory_get_usage();
    $recorder = new Recorder(maxSpans: $n + 10);
    $recorder->startTrace('cli', 'bench');
    for ($i = 0; $i < $n; ++$i) {
        $recorder->startSpan('span', SpanKind::Internal, bench_attributes($i))->end();
    }
    $live = memory_get_usage() - $before;
    $stored = count($recorder->spans());

    $beforeFinish = memory_get_usage();
    $trace = $recorder->finish();
    $afterFinish = memory_get_usage() - $beforeFinish;

    $beforeArray = memory_get_usage();
    $array = $trace->toArray();
    $arrayBytes = memory_get_usage() - $beforeArray;

    $json = json_encode($array, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

    $result[(string) $n] = [
        'spans_requested' => $n,
        'spans_stored_incl_root' => $stored,
        'dropped' => $trace->droppedSpans,
        'recorder_bytes_total' => $live,
        'recorder_bytes_per_span' => round($live / $stored, 1),
        'finish_delta_bytes' => $afterFinish,
        'toarray_bytes_total' => $arrayBytes,
        'toarray_bytes_per_span' => round($arrayBytes / $stored, 1),
        'json_bytes_total' => strlen($json),
        'json_bytes_per_span' => round(strlen($json) / $stored, 1),
    ];

    unset($recorder, $trace, $array, $json);
    gc_collect_cycles();
}

echo json_encode([
    'php' => \PHP_VERSION,
    'attributes_per_span' => 4,
    'gc_enabled' => gc_enabled(),
    'results' => $result,
], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES), "\n";
