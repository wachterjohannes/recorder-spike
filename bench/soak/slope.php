<?php

declare(strict_types=1);

// Least squares slope of memory_usage and rss over the samples, ignoring the first 10 % (warm-up).
// Usage: php bench/soak/slope.php samples.csv  -> JSON with bytes per 1000 requests.
$rows = array_map(static fn ($l) => str_getcsv($l, ',', '"', ''), array_slice(file($argv[1], \FILE_IGNORE_NEW_LINES), 1));
$rows = array_slice($rows, (int) (count($rows) * 0.1));
$slope = static function (array $x, array $y): float {
    $n = count($x);
    $mx = array_sum($x) / $n;
    $my = array_sum($y) / $n;
    $num = $den = 0.0;
    foreach ($x as $i => $xi) {
        $num += ($xi - $mx) * ($y[$i] - $my);
        $den += ($xi - $mx) ** 2;
    }

    return $den ? $num / $den : 0.0;
};
$req = array_map(static fn ($r) => (float) $r[0], $rows);
echo json_encode([
    'samples' => count($rows),
    'first_request' => (int) $req[0],
    'last_request' => (int) end($req),
    'memory_usage_slope_bytes_per_1000_requests' => round($slope($req, array_map(static fn ($r) => (float) $r[1], $rows)) * 1000, 2),
    'rss_slope_kb_per_1000_requests' => round($slope($req, array_map(static fn ($r) => (float) $r[3], $rows)) * 1000, 2),
    'memory_usage_min' => min(array_column($rows, 1)),
    'memory_usage_max' => max(array_column($rows, 1)),
    'rss_kb_min' => min(array_column($rows, 3)),
    'rss_kb_max' => max(array_column($rows, 3)),
    'peak_max' => max(array_column($rows, 2)),
], \JSON_PRETTY_PRINT), "\n";
