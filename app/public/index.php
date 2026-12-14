<?php

$_SERVER['BENCH_T0'] = hrtime(true);

use App\Kernel;

// variables_order of this PHP leaves out E, so real environment variables do not reach $_SERVER on their own.
foreach (['APP_ENV', 'APP_DEBUG', 'RECORDER_VARIANT', 'STUB_URL', 'STUB_SOCKET', 'RECORDER_REDIS_DSN', 'BENCH_PROBE'] as $name) {
    if (false !== ($value = getenv($name))) {
        $_SERVER[$name] = $_ENV[$name] = $value;
    }
}

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static fn (array $context) => new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
