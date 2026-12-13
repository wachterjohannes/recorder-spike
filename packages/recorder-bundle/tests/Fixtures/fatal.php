<?php

// Boots the recorder like the listener does, then dies with a fatal error before kernel.terminate.
declare(strict_types=1);

require $argv[1].'/vendor/autoload.php';

use Recorder\Bundle\EventListener\RequestListener;
use Recorder\Recorder;
use Recorder\Store\FilesystemStore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;

$recorder = new Recorder();
$store = new FilesystemStore($argv[2]);
$listener = new RequestListener($recorder, static fn () => $store);
$kernel = new class implements HttpKernelInterface {
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Symfony\Component\HttpFoundation\Response
    {
        return new Symfony\Component\HttpFoundation\Response();
    }
};
$listener->onRequest(new RequestEvent($kernel, Request::create('/crash'), HttpKernelInterface::MAIN_REQUEST));
$recorder->startSpan('SELECT')->end();
$missing = 'doesNotExist';
(new stdClass())->$missing();
