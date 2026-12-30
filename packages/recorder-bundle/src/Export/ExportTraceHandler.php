<?php

declare(strict_types=1);

namespace Recorder\Bundle\Export;

use Recorder\Bundle\Message\ExportTraceMessage;
use Recorder\Store\StoreInterface;

final class ExportTraceHandler
{
    /**
     * @param \Closure(): StoreInterface $store
     */
    public function __construct(private readonly ExportDispatcher $dispatcher, private readonly \Closure $store)
    {
    }

    public function __invoke(ExportTraceMessage $message): void
    {
        $trace = ($this->store)()->read($message->traceId);
        // Gone from the store: its retention was shorter than the time the message waited. Nothing to retry.
        if (null === $trace) {
            return;
        }
        $this->dispatcher->export([$trace]);
    }
}
