<?php

declare(strict_types=1);

namespace Recorder\Store;

/**
 * file:///absolute/path?retention=7.
 */
final class FilesystemStoreFactory implements StoreFactoryInterface
{
    public function supports(#[\SensitiveParameter] string $dsn): bool
    {
        return str_starts_with($dsn, 'file://');
    }

    public function createStore(#[\SensitiveParameter] string $dsn): StoreInterface
    {
        [$path, $queryString] = array_pad(explode('?', substr($dsn, \strlen('file://')), 2), 2, '');
        parse_str($queryString, $query);

        return new FilesystemStore($path, is_numeric($query['retention'] ?? null) ? (int) $query['retention'] : 7);
    }
}
