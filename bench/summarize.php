<?php

declare(strict_types=1);

// Median, mean, rstdev per variant from a phpbench XML dump, plus per-span and per-query numbers.
// Run: php -n -c bench/php.ini bench/summarize.php <phpbench.xml> <out-dir>

[, $xmlFile, $outDir] = $argv + [null, null, null];
if (null === $xmlFile || null === $outDir) {
    fwrite(\STDERR, "usage: summarize.php <phpbench.xml> <out-dir>\n");
    exit(2);
}

$xml = simplexml_load_file($xmlFile);
$rows = [];
foreach ($xml->suite->benchmark as $benchmark) {
    $class = substr((string) $benchmark['class'], (int) strrpos((string) $benchmark['class'], '\\') + 1);
    foreach ($benchmark->subject as $subject) {
        foreach ($subject->variant as $variant) {
            $set = '';
            foreach ($variant->{'parameter-set'} ?? [] as $ps) {
                foreach ($ps->parameter ?? [] as $p) {
                    $set = (string) ($p['value'] ?? '');
                }
            }
            $times = [];
            foreach ($variant->iteration as $it) {
                $times[] = (float) $it['time-avg'];
            }
            sort($times);
            $n = count($times);
            $median = 0 === $n % 2 ? ($times[intdiv($n, 2) - 1] + $times[intdiv($n, 2)]) / 2 : $times[intdiv($n, 2)];
            $mean = array_sum($times) / $n;
            $sd = sqrt(array_sum(array_map(static fn (float $t): float => ($t - $mean) ** 2, $times)) / $n);
            $rows[] = [
                'benchmark' => $class,
                'subject' => (string) $subject['name'],
                'set' => $set,
                'revs' => (int) $variant['revs'],
                'iterations' => $n,
                'median_us' => round($median, 3),
                'mean_us' => round($mean, 3),
                'min_us' => round($times[0], 3),
                'max_us' => round($times[$n - 1], 3),
                'rstdev_pct' => round($mean > 0 ? $sd / $mean * 100 : 0, 2),
            ];
        }
    }
}

foreach ($rows as &$r) {
    $units = ctype_digit($r['set']) ? (int) $r['set'] : ('DoctrineBench' === $r['benchmark'] ? 100 : 0);
    if ($units > 0) {
        $r['unit_count'] = $units;
        $r['median_us_per_unit'] = round($r['median_us'] / $units, 4);
    }
}
unset($r);

$find = static function (string $subject) use ($rows): ?array {
    foreach ($rows as $r) {
        if ($r['subject'] === $subject) {
            return $r;
        }
    }

    return null;
};
$plain = $find('benchWithoutMiddleware');
$null = $find('benchMiddlewareNullRecorder');
$rec = $find('benchMiddlewareRecorder');
$middleware = null;
if ($plain && $null && $rec) {
    $middleware = [
        'null_recorder_extra_us_per_query' => round(($null['mean_us'] - $plain['mean_us']) / 100, 4),
        'recorder_extra_us_per_query' => round(($rec['mean_us'] - $plain['mean_us']) / 100, 4),
        'null_recorder_extra_us_per_query_median' => round(($null['median_us'] - $plain['median_us']) / 100, 4),
        'recorder_extra_us_per_query_median' => round(($rec['median_us'] - $plain['median_us']) / 100, 4),
        'baseline_us_per_query_median' => round($plain['median_us'] / 100, 4),
    ];
}

if (!is_dir($outDir)) {
    mkdir($outDir, 0o775, true);
}
file_put_contents($outDir.'/summary.json', json_encode(['rows' => $rows, 'doctrine_middleware' => $middleware], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n");
$fh = fopen($outDir.'/summary.csv', 'w');
$cols = ['benchmark', 'subject', 'set', 'revs', 'iterations', 'median_us', 'mean_us', 'min_us', 'max_us', 'rstdev_pct', 'unit_count', 'median_us_per_unit'];
fputcsv($fh, $cols, ',', '"', '');
foreach ($rows as $r) {
    fputcsv($fh, array_map(static fn (string $c) => $r[$c] ?? '', $cols), ',', '"', '');
}
fclose($fh);
