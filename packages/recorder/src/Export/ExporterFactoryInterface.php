<?php

declare(strict_types=1);

namespace Recorder\Export;

/**
 * One per backend. A package that brings an exporter brings its factory, as the transports of the Mailer do.
 */
interface ExporterFactoryInterface
{
    public function supports(#[\SensitiveParameter] string $dsn): bool;

    public function createExporter(#[\SensitiveParameter] string $dsn): ExporterInterface;
}
