<?php

// Where does the 0.3 ms of the end-to-end run come from? Two loops per variant, same process, OPcache on:
//   fresh  = new Kernel + boot + handle + terminate + shutdown per iteration (what php-fpm does per request, minus the SAPI)
//   reused = one Kernel, handle + terminate per iteration (worker mode)
// Usage: php -n -c bench/php.ini bench/gap/request-loop.php VARIANT [ITERATIONS] [ROUTE]  -> one JSON line, microseconds.
declare(strict_types=1);

$variant = $argv[1] ?? 'A';
$n = (int) ($argv[2] ?? 2000);
$route = $argv[3] ?? '/typical';
$root = dirname(__DIR__, 2).'/app';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'prod';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';
$_SERVER['RECORDER_VARIANT'] = $_ENV['RECORDER_VARIANT'] = $variant;
$_SERVER['APP_SECRET'] = $_ENV['APP_SECRET'] = 'demo-not-a-secret';
$_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///'.$root.'/var/demo.db';
$_SERVER['RECORDER_DSN'] = $_ENV['RECORDER_DSN'] = 'file://'.$root.'/var/recorder-bench';

if (getenv('GC_OFF')) {
    gc_disable();
}
require $root.'/vendor/autoload.php';

$once = static function (App\Kernel $kernel) use ($route): void {
    $request = Symfony\Component\HttpFoundation\Request::create($route);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
};
$median = static function (array $v): float {
    sort($v);

    return $v[intdiv(count($v), 2)];
};

// warm-up: builds caches, fills OPcache
for ($i = 0; $i < 50; ++$i) {
    $k = new App\Kernel('prod', false);
    $k->boot();
    $once($k);
    $k->shutdown();
}

$fresh = [];
for ($i = 0; $i < $n; ++$i) {
    $t = hrtime(true);
    $k = new App\Kernel('prod', false);
    $k->boot();
    $once($k);
    $k->shutdown();
    $fresh[] = (hrtime(true) - $t) / 1000;
    unset($k);
}

if (getenv('FRESH_ONLY')) {
    echo json_encode(['variant' => $variant, 'abl' => getenv('ABL') ?: '', 'route' => $route, 'fresh_us_median' => round($median($fresh), 1)]), "\n";
    exit(0);
}
$k = new App\Kernel('prod', false);
$k->boot();
for ($i = 0; $i < 50; ++$i) {
    $once($k);
}
$reused = [];
for ($i = 0; $i < $n; ++$i) {
    $t = hrtime(true);
    $once($k);
    $reused[] = (hrtime(true) - $t) / 1000;
}

// boot only
$boot = [];
for ($i = 0; $i < $n; ++$i) {
    $t = hrtime(true);
    $kb = new App\Kernel('prod', false);
    $kb->boot();
    $boot[] = (hrtime(true) - $t) / 1000;
    $kb->shutdown();
    unset($kb);
}

echo json_encode([
    'variant' => $variant, 'route' => $route, 'iterations' => $n,
    'fresh_us_median' => round($median($fresh), 1),
    'reused_us_median' => round($median($reused), 1),
    'boot_us_median' => round($median($boot), 1),
    'classes_loaded' => count(get_declared_classes()),
    'files_included' => count(get_included_files()),
]), "\n";
if (class_exists(Recorder\Acc::class) && [] !== Recorder\Acc::$t) {
    $per = [];
    foreach (Recorder\Acc::$t as $k => $v) {
        $per[$k] = ['calls' => Recorder\Acc::$n[$k], 'total_ms' => round($v / 1e6, 2), 'ns_per_call' => (int) ($v / Recorder\Acc::$n[$k])];
    }
    fwrite(\STDERR, json_encode($per, \JSON_PRETTY_PRINT)."\n");
}
