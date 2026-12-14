<?php

// Cost per query on the path the ORM really takes: a new prepared statement per query (prepare + bindValue + execute + fetch).
// The micro benchmark (bench/benchmarks/DoctrineBench.php) reuses one prepared statement and so skips prepare and bindValue.
// Configs are interleaved per round, the result is the median over the rounds, in microseconds per query.
// Usage: php -n -c bench/php.ini bench/gap/query-path.php [ROUNDS] [QUERIES_PER_ROUND]
declare(strict_types=1);

require \dirname(__DIR__, 2).'/vendor/autoload.php';

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Recorder\Bundle\Doctrine\RecorderMiddleware;
use Recorder\Bundle\Doctrine\StatementCounter;
use Recorder\NullRecorder;
use Recorder\Recorder;

$rounds = (int) ($argv[1] ?? 300);
$queries = (int) ($argv[2] ?? 200);
$sql = 'SELECT t0.id, t0.name FROM item t0 WHERE t0.id = ?';

$make = static function (array $middlewares) {
    $config = new Configuration();
    $config->setMiddlewares($middlewares);
    $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
    $conn->executeStatement('CREATE TABLE item (id INTEGER PRIMARY KEY, name TEXT)');
    for ($i = 1; $i <= 200; ++$i) {
        $conn->executeStatement('INSERT INTO item (id, name) VALUES (?, ?)', [$i, 'name'.$i]);
    }

    return $conn;
};

$recorder = new Recorder();
$counter = new StatementCounter();
$configs = [
    'none' => [$make([]), null, null],
    'null_recorder' => [$make([new RecorderMiddleware(new NullRecorder(), new StatementCounter())]), null, null],
    'recording' => [$make([new RecorderMiddleware($recorder, $counter)]), $recorder, $counter],
];

$run = static function (string $mode, array $config) use ($queries, $sql): float {
    [$conn, $recorder, $counter] = $config;
    $root = $recorder?->startTrace('http', 'GET bench');
    $t = hrtime(true);
    if ('new_statement' === $mode) {
        for ($i = 1; $i <= $queries; ++$i) {
            $conn->executeQuery($sql, [$i])->fetchAssociative();
        }
    } else {
        $stmt = $conn->prepare($sql);
        for ($i = 1; $i <= $queries; ++$i) {
            $stmt->bindValue(1, $i);
            $stmt->executeQuery()->fetchAssociative();
        }
    }
    $elapsed = (hrtime(true) - $t) / 1000 / $queries;
    $root?->end();
    $recorder?->finish();
    $counter?->reset();

    return $elapsed;
};

$samples = [];
foreach (['new_statement', 'reused_statement'] as $mode) {
    for ($r = 0; $r < $rounds + 20; ++$r) {
        foreach ($configs as $name => $config) {
            $us = $run($mode, $config);
            if ($r >= 20) {
                $samples[$mode][$name][] = $us;
            }
        }
    }
}
$median = static function (array $v): float {
    sort($v);

    return $v[intdiv(\count($v), 2)];
};
$out = ['rounds' => $rounds, 'queries_per_round' => $queries];
foreach ($samples as $mode => $byConfig) {
    $base = $median($byConfig['none']);
    foreach ($byConfig as $name => $v) {
        $out[$mode][$name] = ['us_per_query' => round($median($v), 3), 'delta_to_none' => round($median($v) - $base, 3)];
    }
}
echo json_encode($out, \JSON_PRETTY_PRINT), "\n";
