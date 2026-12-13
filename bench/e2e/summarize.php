<?php

// Summarizes results.jsonl files into markdown tables: median and range per variant, and the paired
// difference to variant A with a 95 % confidence interval (t distribution, paired by repetition).
// Usage: php summarize.php results.jsonl [results2.jsonl ...]
declare(strict_types=1);

const T95 = [1 => 12.706, 2 => 4.303, 3 => 3.182, 4 => 2.776, 5 => 2.571, 6 => 2.447, 7 => 2.365, 8 => 2.306, 9 => 2.262, 10 => 2.228, 11 => 2.201, 12 => 2.179, 14 => 2.145, 19 => 2.093, 29 => 2.045];

function t95(int $df): float
{
    foreach (T95 as $k => $v) {
        if ($df <= $k) {
            return $v;
        }
    }

    return 1.96;
}

function median(array $v): float
{
    sort($v);
    $n = count($v);

    return 0 === $n ? \NAN : ($n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2);
}

function fmt(float $x, int $d = 2): string
{
    return is_nan($x) ? '-' : number_format($x, $d, '.', '');
}

$rows = [];
foreach (array_slice($argv, 1) as $file) {
    foreach (file($file, \FILE_IGNORE_NEW_LINES) as $line) {
        $r = json_decode($line, true);
        if (is_array($r)) {
            $rows[] = $r;
        }
    }
}

$metrics = [
    'rps' => 'req/s', 'p50_ms' => 'p50 ms', 'p95_ms' => 'p95 ms', 'p99_ms' => 'p99 ms', 'cpu_ms' => 'CPU ms/req',
    'wall_ms' => 'fpm wall ms',
];
$groups = [];
foreach ($rows as $r) {
    $key = $r['pass'].' | '.($r['route'] ?? ($r['mix'] ? 'mixed' : 'typical')).' | '.(isset($r['connections']) ? 'c='.$r['connections'] : 'rate='.$r['rate']);
    $groups[$key][$r['variant']][$r['rep']] = $r['result'];
}
foreach ($groups as $key => $byVariant) {
    echo "\n### $key\n\n";
    $metricList = array_filter(array_keys($metrics), static fn ($m) => isset(current(current($byVariant))[$m]));
    echo '| variant | n | '.implode(' | ', array_map(static fn ($m) => $metrics[$m].' median (min..max)', $metricList))." | non-200 |\n";
    echo '|---|---|'.str_repeat('---|', count($metricList) + 1)."\n";
    foreach ($byVariant as $variant => $reps) {
        $cells = [];
        foreach ($metricList as $m) {
            $vals = array_filter(array_column($reps, $m), static fn ($v) => null !== $v);
            $cells[] = $vals ? fmt(median($vals)).' ('.fmt(min($vals)).'..'.fmt(max($vals)).')' : '-';
        }
        $bad = array_sum(array_map(static fn ($r) => ($r['non200'] ?? 0) + ($r['non2xx'] ?? 0), $reps));
        echo "| $variant | ".count($reps).' | '.implode(' | ', $cells)." | $bad |\n";
    }
    if (isset($byVariant['A'])) {
        echo "\nPaired difference to A (mean of per-repetition differences, 95 % CI):\n\n| variant | ".implode(' | ', array_map(static fn ($m) => 'Δ '.$metrics[$m], $metricList))." |\n|---|".str_repeat('---|', count($metricList))."\n";
        foreach ($byVariant as $variant => $reps) {
            if ('A' === $variant) {
                continue;
            }
            $cells = [];
            foreach ($metricList as $m) {
                $d = [];
                foreach ($reps as $rep => $res) {
                    if (isset($byVariant['A'][$rep][$m], $res[$m])) {
                        $d[] = $res[$m] - $byVariant['A'][$rep][$m];
                    }
                }
                $n = count($d);
                if ($n < 2) {
                    $cells[] = '-';
                    continue;
                }
                $mean = array_sum($d) / $n;
                $sd = sqrt(array_sum(array_map(static fn ($x) => ($x - $mean) ** 2, $d)) / ($n - 1));
                $ci = t95($n - 1) * $sd / sqrt($n);
                $cells[] = fmt($mean, 3).' ± '.fmt($ci, 3);
            }
            echo "| $variant | ".implode(' | ', $cells)." |\n";
        }
    }
}
