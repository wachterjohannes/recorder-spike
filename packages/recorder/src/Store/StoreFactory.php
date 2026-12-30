<?php

declare(strict_types=1);

namespace Recorder\Store;

/**
 * Asks every factory it was given. Only the filesystem store is part of this package.
 */
final class StoreFactory
{
    /** Stores that live in packages of their own. Used by fromDsn() and to say what to install. */
    private const BRIDGES = [
        'redis' => ['Recorder\Bridge\Redis\RedisStoreFactory', 'recorder/redis-store'],
    ];

    /**
     * @param iterable<StoreFactoryInterface> $factories
     */
    public function __construct(private readonly iterable $factories)
    {
    }

    /**
     * For use without a container, such as bin/recorder: the filesystem store and every installed bridge.
     */
    public static function fromDsn(#[\SensitiveParameter] string $dsn): StoreInterface
    {
        $factories = [new FilesystemStoreFactory()];
        foreach (self::bridgeClasses() as $class) {
            // Checked at runtime: the bridge is another package and may be missing or older.
            if (is_a($class, StoreFactoryInterface::class, true)) {
                $factories[] = new $class();
            }
        }

        return (new self($factories))->createStore($dsn);
    }

    public function createStore(#[\SensitiveParameter] string $dsn): StoreInterface
    {
        foreach ($this->factories as $factory) {
            if ($factory->supports($dsn)) {
                return $factory->createStore($dsn);
            }
        }
        $scheme = strstr($dsn, '://', true) ?: '';
        if (isset(self::BRIDGES[$scheme])) {
            throw new \LogicException(\sprintf('No store for "%s://" is installed. Try running "composer require %s".', $scheme, self::BRIDGES[$scheme][1]));
        }

        // The DSN can hold a password: only its scheme is named.
        throw new \InvalidArgumentException(\sprintf('Unsupported store DSN "%s".', preg_replace('#://.*#s', '://…', $dsn)));
    }

    /**
     * @return list<string>
     */
    private static function bridgeClasses(): array
    {
        return array_values(array_unique(array_column(self::BRIDGES, 0)));
    }
}
