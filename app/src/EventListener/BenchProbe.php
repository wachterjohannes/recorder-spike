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
    /** @var array<string, int> */
    private static array $marks = [];

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4096)]
    public function onRequest(): void
    {
        self::$marks['request'] = hrtime(true);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -4096)]
    public function onResponse(): void
    {
        self::$marks['response'] = hrtime(true);
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: 4096)]
    public function onTerminateStart(): void
    {
        self::$marks['terminate'] = hrtime(true);
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: -4096)]
    public function onTerminate(TerminateEvent $event): void
    {
        $file = $_SERVER['BENCH_PROBE'] ?? '-';
        if ('-' === $file) {
            return;
        }
        $t0 = $_SERVER['BENCH_T0'] ?? hrtime(true);
        $us = static fn (string $k): int => (int) ((((self::$marks[$k] ?? $t0) - $t0)) / 1000);
        file_put_contents($file, \sprintf(
            "%s %d %d %d %d %d %d\n",
            $event->getRequest()->getPathInfo(), memory_get_peak_usage(), memory_get_peak_usage(true),
            $us('request'), $us('response'), $us('terminate'), (int) ((hrtime(true) - $t0) / 1000),
        ), \FILE_APPEND);
    }
}
