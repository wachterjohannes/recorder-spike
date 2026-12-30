<?php

declare(strict_types=1);

namespace Recorder\Bundle;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Recorder\Bundle\Export\ExportDispatcher;
use Recorder\Sampler;
use Recorder\Store\Gate;
use Recorder\Store\StoreInterface;
use Recorder\Trace;

/**
 * The one place a finished trace goes through, whatever started it: a request, a command or a message.
 * The store first, then the exporters. Nothing in here throws.
 */
final class TraceWriter
{
    /**
     * @param \Closure(): StoreInterface $store resolved late, so a bad DSN cannot break the operation
     */
    public function __construct(
        private readonly \Closure $store,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly Sampler $sampler = new Sampler(),
        private readonly ?ExportDispatcher $exports = null,
    ) {
    }

    public function write(?Trace $trace, string $failurePrefix = 'Recorder failed to write a trace: '): void
    {
        try {
            if (null === $trace || !$this->sampler->keep($trace)) {
                return;
            }
        } catch (\Throwable $e) {
            $this->logFailure($failurePrefix.$e->getMessage());

            return;
        }
        try {
            ($this->store)()->write($trace);
        } catch (\Throwable $e) {
            $this->logFailure($failurePrefix.$e->getMessage());
        }
        if (null === $this->exports) {
            return;
        }
        try {
            $this->exports->dispatch($trace);
        } catch (\Throwable $e) {
            $this->logFailure('Recorder failed to export a trace: '.$e->getMessage());
        }
    }

    /**
     * At most one log line a minute. A dead store must not turn into a flood of log lines.
     */
    public function logFailure(string $message): void
    {
        // php-fpm workers share nothing: the throttle has to live outside the process.
        if (Gate::isTripped('log', 60)) {
            return;
        }
        Gate::trip('log');
        $this->logger->error($message);
    }
}
