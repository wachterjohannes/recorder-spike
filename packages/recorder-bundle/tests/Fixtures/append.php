<?php

declare(strict_types=1);

require $argv[1].'/vendor/autoload.php';

use Recorder\Recorder;
use Recorder\Store\FilesystemStore;

$store = new FilesystemStore($argv[2]);
for ($i = 0; $i < (int) $argv[3]; ++$i) {
    $recorder = new Recorder();
    $root = $recorder->startTrace('http', 'GET /worker');
    for ($s = 0; $s < 30; ++$s) {
        $recorder->startSpan('SELECT', attributes: ['db.query.text' => str_repeat('x', 200)])->end();
    }
    $root->end();
    $trace = $recorder->finish();
    if (null !== $trace) {
        $store->write($trace);
    }
}
