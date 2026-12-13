<?php

declare(strict_types=1);

namespace Recorder\Store;

final class StoreFactory
{
    public static function fromDsn(string $dsn): StoreInterface
    {
        if (str_starts_with($dsn, 'file://')) {
            return new FilesystemStore(substr($dsn, \strlen('file://')));
        }

        throw new \InvalidArgumentException(\sprintf('Unsupported store DSN "%s".', preg_replace('#://.*#', '://…', $dsn)));
    }
}
