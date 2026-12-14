<?php

// Tests one explanation for the gap: in a real request other code runs between two queries (the ORM hydrates,
// about 50 us per query on /nplus1) and pushes the Recorder's code and data out of the CPU caches.
// Same path as query-path.php (new statement per query), each query timed on its own, with a "polluter" between queries
// that is not on the clock: none, PHP work of about 50 us, touching N MB of memory, or both.
// Usage: php -n -c bench/php.ini bench/gap/cold-path.php [ROUNDS] [QUERIES_PER_ROUND]
declare(strict_types=1);

require \dirname(__DIR__, 2).'/vendor/autoload.php';

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Recorder\Bundle\Doctrine\RecorderMiddleware;
use Recorder\Bundle\Doctrine\StatementCounter;
use Recorder\NullRecorder;
use Recorder\Recorder;

$rounds = (int) ($argv[1] ?? 60);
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

$big = str_repeat('x', 32 * 1024 * 1024);
$work = static function (int $seed): int {
    $rows = [];
    for ($i = 0; $i < 120; ++$i) {
        $o = new stdClass();
        $o->id = $i + $seed;
        $o->body = str_repeat(\chr(65 + $i % 26), 48);
        $rows['k'.($i * 7919 % 1000)] = $o;
    }
    ksort($rows);

    return \strlen(serialize($rows)) + \count(array_filter($rows, static fn ($o) => $o->id % 3));
};
$touch = static function (int $mb) use ($big): int {
    $sum = 0;
    for ($p = 0, $end = $mb * 1024 * 1024; $p < $end; $p += 64) {
        $sum += \ord($big[$p]);
    }

    return $sum;
};
$polluters = [
    'hot (no work between queries)' => static fn (int $i) => 0,
    'php work ~50us between queries' => static fn (int $i) => $work($i),
    'touch 1 MB between queries' => static fn (int $i) => $touch(1),
    'touch 16 MB between queries' => static fn (int $i) => $touch(16),
    'php work + touch 16 MB' => static fn (int $i) => $work($i) + $touch(16),
];

$median = static function (array $v): float {
    sort($v);

    return $v[intdiv(\count($v), 2)];
};
$out = [];
foreach ($polluters as $label => $pollute) {
    $samples = [];
    $polluteUs = [];
    for ($r = 0; $r < $rounds + 3; ++$r) {
        $order = array_keys($configs);
        shuffle($order);
        foreach ($order as $name) {
            [$conn, $rec, $cnt] = $configs[$name];
            $root = $rec?->startTrace('http', 'GET bench');
            $sum = 0;
            for ($i = 1; $i <= $queries; ++$i) {
                $p = hrtime(true);
                $pollute($i);
                $t = hrtime(true);
                $conn->executeQuery($sql, [$i])->fetchAssociative();
                $sum += hrtime(true) - $t;
                $polluteUs[] = ($t - $p) / 1000;
            }
            $root?->end();
            $rec?->finish();
            $cnt?->reset();
            if ($r >= 3) {
                $samples[$name][] = $sum / 1000 / $queries;
            }
        }
    }
    $base = $median($samples['none']);
    $out[$label] = [
        'polluter_us' => round($median($polluteUs), 1),
        'none_us_per_query' => round($base, 2),
        'wrappers_delta_us' => round($median($samples['null_recorder']) - $base, 2),
        'recording_delta_us' => round($median($samples['recording']) - $base, 2),
    ];
}
echo json_encode($out, \JSON_PRETTY_PRINT), "\n";
