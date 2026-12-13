<?php

declare(strict_types=1);

// Parses the output of wrk --latency (file in argv[1]) and merges the fpm stats JSON (argv[2]). Prints one JSON line.
$o = (string) file_get_contents($argv[1]);
$ms = static function (string $v): float {
    if (!preg_match('/^([0-9.]+)(us|ms|s)$/', $v, $m)) {
        return -1.0;
    }

    return (float) $m[1] * ['us' => 0.001, 'ms' => 1, 's' => 1000][$m[2]];
};
preg_match('/Requests\/sec:\s+([0-9.]+)/', $o, $rps);
preg_match('/50%\s+(\S+)/', $o, $p50);
preg_match('/90%\s+(\S+)/', $o, $p90);
preg_match('/99%\s+(\S+)/', $o, $p99);
preg_match('/Non-2xx or 3xx responses:\s+(\d+)/', $o, $non);
preg_match('/Socket errors: (.*)/', $o, $sock);
preg_match('/Latency\s+(\S+)\s+(\S+)\s+(\S+)/', $o, $lat);
$wrk = [
    'rps' => (float) ($rps[1] ?? 0),
    'p50_ms' => $ms($p50[1] ?? ''), 'p90_ms' => $ms($p90[1] ?? ''), 'p99_ms' => $ms($p99[1] ?? ''),
    'max_ms' => $ms($lat[3] ?? ''),
    'non2xx' => (int) ($non[1] ?? 0), 'socket_errors' => $sock[1] ?? '',
];
echo json_encode($wrk + (json_decode($argv[2] ?? '{}', true) ?: [])), "\n";
