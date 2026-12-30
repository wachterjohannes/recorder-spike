<?php

declare(strict_types=1);

namespace Recorder\Export;

/**
 * Pushes finished traces to a backend that Recorder never reads from.
 */
interface ExporterInterface
{
    /**
     * @param list<array<string, mixed>> $traces traces in storage format, as StoreInterface::read() returns them
     */
    public function export(array $traces): void;
}
