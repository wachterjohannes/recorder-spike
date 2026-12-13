<?php

declare(strict_types=1);

// Reads a k6 --summary-export file (argv[1]) and the fpm stats JSON (argv[2]). Prints one JSON line.
$s = json_decode((string) file_get_contents($argv[1]), true);
$d = $s['metrics']['http_req_duration'] ?? [];
$out = [
    'p50_ms' => $d['med'] ?? null,
    'p90_ms' => $d['p(90)'] ?? null,
    'p95_ms' => $d['p(95)'] ?? null,
    'p99_ms' => $d['p(99)'] ?? null,
    'max_ms' => $d['max'] ?? null,
    'avg_ms' => $d['avg'] ?? null,
    'requests' => $s['metrics']['http_reqs']['count'] ?? null,
    'rps' => $s['metrics']['http_reqs']['rate'] ?? null,
    'dropped_iterations' => $s['metrics']['dropped_iterations']['count'] ?? 0,
    'failed_checks' => $s['root_group']['checks']['ok']['fails'] ?? ($s['metrics']['checks']['fails'] ?? null),
];
echo json_encode($out + (json_decode($argv[2] ?? '{}', true) ?: [])), "\n";
