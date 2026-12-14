<?php

// Files a single request includes, per variant. Usage: php -n -c bench/php.ini bench/gap/files-loaded.php VARIANT ROUTE
declare(strict_types=1);

$root = \dirname(__DIR__, 2).'/app';
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'prod';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';
$_SERVER['RECORDER_VARIANT'] = $_ENV['RECORDER_VARIANT'] = $argv[1];
$_SERVER['APP_SECRET'] = 'demo-not-a-secret';
$_SERVER['DATABASE_URL'] = 'sqlite:///'.$root.'/var/demo.db';
$_SERVER['RECORDER_DSN'] = 'file://'.$root.'/var/recorder-bench';
if (false !== getenv('STUB_SOCKET')) {
    $_SERVER['STUB_URL'] = 'http://stub.local/';
    $_SERVER['STUB_SOCKET'] = getenv('STUB_SOCKET');
}
require $root.'/vendor/autoload.php';
$kernel = new App\Kernel('prod', false);
$request = Symfony\Component\HttpFoundation\Request::create($argv[2]);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);
echo implode("\n", array_map('realpath', get_included_files())), "\n";
