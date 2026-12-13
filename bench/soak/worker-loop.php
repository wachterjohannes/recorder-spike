<?php

// Worker mode soak: one booted Kernel handles N requests in a loop, the way FrankenPHP/RoadRunner workers do.
// FrankenPHP is not installed (brew builds php-zts from an untrusted tap), so this loop stands in for it.
// Usage: php -n -c bench/php.ini bench/soak/worker-loop.php VARIANT N [ROUTE] [SAMPLE_EVERY] > samples.csv
declare(strict_types=1);

$variant = $argv[1] ?? 'A';
$n = (int) ($argv[2] ?? 10000);
$route = $argv[3] ?? '/typical';
$every = (int) ($argv[4] ?? 1000);
$root = dirname(__DIR__, 2).'/app';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'prod';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';
$_SERVER['RECORDER_VARIANT'] = $_ENV['RECORDER_VARIANT'] = 'A2' === $variant ? 'A' : $variant;
$_SERVER['RECORDER_DSN'] = $_ENV['RECORDER_DSN'] = 'file://'.($_SERVER['SOAK_DIR'] ?? sys_get_temp_dir().'/recorder-soak');
$_SERVER['RECORDER_REDIS_DSN'] = 'redis://127.0.0.1:36261?ttl=120&prefix=soak:';

require $root.'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env');
$kernel = new App\Kernel('prod', false);
$kernel->boot();

fwrite(\STDOUT, "request,memory_usage,memory_peak,rss_kb\n");
$rss = static fn (): int => (int) trim((string) shell_exec('ps -o rss= -p '.getmypid()));
for ($i = 1; $i <= $n; ++$i) {
    if (1 === $i % $every || 1 === $i) {
        memory_reset_peak_usage();
    }
    $request = Symfony\Component\HttpFoundation\Request::create($route);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    unset($request, $response);
    if (0 === $i % $every) {
        gc_collect_cycles();
        fprintf(\STDOUT, "%d,%d,%d,%d\n", $i, memory_get_usage(), memory_get_peak_usage(), $rss());
        memory_reset_peak_usage();
    }
}
