<?php

declare(strict_types=1);

// Reads the php-fpm access log (format "%{milli}d %C %M %s") and prints JSON:
// requests, mean wall ms, mean cpu ms per request (cpu% x wall / 100), mean and max peak memory in KB, non-200 count.
$n = 0;
$wall = $cpu = $mem = 0.0;
$maxMem = 0;
$bad = 0;
$lines = @file($argv[1], \FILE_IGNORE_NEW_LINES) ?: [];
foreach ($lines as $line) {
    $f = preg_split('/\s+/', trim($line));
    if (4 !== count($f)) {
        continue;
    }
    [$ms, $c, $m, $status] = $f;
    ++$n;
    $wall += (float) $ms;
    $cpu += (float) $c * (float) $ms / 100;
    $mem += (float) $m / 1024;
    $maxMem = max($maxMem, (int) ($m / 1024));
    $bad += '200' === $status ? 0 : 1;
}
echo json_encode([
    'fpm_requests' => $n,
    'wall_ms' => $n ? round($wall / $n, 4) : null,
    'cpu_ms' => $n ? round($cpu / $n, 4) : null,
    'peak_mem_kb_mean' => $n ? round($mem / $n, 1) : null,
    'peak_mem_kb_max' => $maxMem,
    'non200' => $bad,
]), "\n";
