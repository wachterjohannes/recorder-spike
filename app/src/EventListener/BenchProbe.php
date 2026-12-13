<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Benchmark only. When BENCH_PROBE names a file, every request appends its peak memory in bytes.
 * Runs after the Recorder flush, so the peak includes it. php-fpm's %M only reports 2 MB steps.
 */
final class BenchProbe
{
    #[AsEventListener(event: KernelEvents::TERMINATE, priority: -4096)]
    public function onTerminate(TerminateEvent $event): void
    {
        $file = $_SERVER['BENCH_PROBE'] ?? '-';
        if ('-' === $file) {
            return;
        }
        file_put_contents($file, \sprintf("%s %d %d\n", $event->getRequest()->getPathInfo(), memory_get_peak_usage(), memory_get_peak_usage(true)), \FILE_APPEND);
    }
}
