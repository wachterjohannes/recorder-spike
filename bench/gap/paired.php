<?php

// Paired comparison of variants inside one process: every iteration runs each config once, in random order,
// with a fresh Kernel per request (as under php-fpm, but classes stay loaded). Drift hits all configs equally.
// Prints per config the mean difference to the first config with a 95 % interval, in microseconds.
// Usage: php -n -c bench/php.ini bench/gap/paired.php ROUTE ITERATIONS CONFIG [CONFIG...]   CONFIG = VARIANT[:ABLATION]
declare(strict_types=1);

$route = $argv[1];
$n = (int) $argv[2];
$configs = \array_slice($argv, 3);
$root = \dirname(__DIR__, 2).'/app';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'prod';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';
$_SERVER['APP_SECRET'] = $_ENV['APP_SECRET'] = 'demo-not-a-secret';
$_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///'.$root.'/var/demo.db';
$_SERVER['RECORDER_DSN'] = $_ENV['RECORDER_DSN'] = 'file://'.$root.'/var/recorder-bench';
if (false !== getenv('STUB_SOCKET')) {
    $_SERVER['STUB_URL'] = 'http://stub.local/';
    $_SERVER['STUB_SOCKET'] = getenv('STUB_SOCKET');
}

require $root.'/vendor/autoload.php';

$once = static function (string $config) use ($route): float {
    [$variant, $ablation] = explode(':', $config.':');
    $_SERVER['RECORDER_VARIANT'] = $_ENV['RECORDER_VARIANT'] = $variant;
    $_SERVER['ABL'] = $ablation;
    // Garbage of the previous request must not be collected on this one's clock. php-fpm starts every request clean.
    gc_collect_cycles();
    $t = hrtime(true);
    $kernel = new App\Kernel('prod', false);
    $kernel->boot();
    $request = Symfony\Component\HttpFoundation\Request::create($route);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $kernel->shutdown();

    return (hrtime(true) - $t) / 1000;
};

for ($i = 0; $i < 30; ++$i) {
    foreach ($configs as $c) {
        $once($c);
    }
}
$samples = [];
for ($i = 0; $i < $n; ++$i) {
    $order = $configs;
    shuffle($order);
    foreach ($order as $c) {
        $samples[$c][$i] = $once($c);
    }
}
$base = $configs[0];
$out = ['route' => $route, 'iterations' => $n];
foreach ($configs as $c) {
    $d = [];
    foreach ($samples[$c] as $i => $v) {
        $d[] = $v - $samples[$base][$i];
    }
    sort($d);
    // trimmed: drop the top and bottom 5 %, a timer interrupt in one request must not move the mean
    $d = \array_slice($d, (int) ($n * 0.05), $n - 2 * (int) ($n * 0.05));
    $m = array_sum($d) / \count($d);
    $sd = sqrt(array_sum(array_map(static fn ($x) => ($x - $m) ** 2, $d)) / (\count($d) - 1));
    $abs = $samples[$c];
    sort($abs);
    $out['configs'][$c] = ['median_us' => round($abs[intdiv($n, 2)], 1), 'delta_us' => round($m, 1), 'ci95_us' => round(1.96 * $sd / sqrt(\count($d)), 1)];
}
echo json_encode($out), "\n";
