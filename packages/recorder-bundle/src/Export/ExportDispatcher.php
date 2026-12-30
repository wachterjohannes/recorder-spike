<?php

declare(strict_types=1);

namespace Recorder\Bundle\Export;

use Recorder\Bundle\Message\ExportTraceMessage;
use Recorder\Export\ExporterInterface;
use Recorder\Trace;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Same pattern as Symfony\Component\Mailer\Mailer: without a bus the exporters run right here,
 * with a bus a message is dispatched and the Messenger routing decides where the export happens.
 */
final class ExportDispatcher
{
    /**
     * @param iterable<ExporterInterface> $exporters
     */
    public function __construct(
        private readonly iterable $exporters,
        private readonly ?MessageBusInterface $bus = null,
    ) {
    }

    /**
     * Called after the store has written the trace.
     */
    public function dispatch(Trace $trace): void
    {
        if (null === $this->bus) {
            $this->export([$trace->toArray()]);

            return;
        }
        $this->bus->dispatch(new ExportTraceMessage($trace->traceId));
    }

    /**
     * Every exporter runs, also when an earlier one failed. The first failure is thrown at the end.
     *
     * @param list<array<string, mixed>> $traces
     */
    public function export(array $traces): void
    {
        $failure = null;
        foreach ($this->exporters as $exporter) {
            try {
                $exporter->export($traces);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if (null !== $failure) {
            throw $failure;
        }
    }
}
