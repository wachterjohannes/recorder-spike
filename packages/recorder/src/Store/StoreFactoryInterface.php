<?php

declare(strict_types=1);

namespace Recorder\Store;

/**
 * One per kind of store. A package that brings a store brings its factory, as the transports of Messenger do.
 */
interface StoreFactoryInterface
{
    public function supports(#[\SensitiveParameter] string $dsn): bool;

    public function createStore(#[\SensitiveParameter] string $dsn): StoreInterface;
}
