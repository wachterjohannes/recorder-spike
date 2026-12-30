<?php

declare(strict_types=1);

namespace Recorder\Bridge\Redis;

use Predis\Client;
use Recorder\Store\StoreFactoryInterface;
use Recorder\Store\StoreInterface;

/**
 * redis://[password@]host[:port][/db]?ttl=3600&timeout=0.25&prefix=recorder:&breaker=5&persistent=0
 * Uses predis/predis. Symfony Cache and Messenger also accept ext-redis and Relay. Not done in the spike.
 */
final class RedisStoreFactory implements StoreFactoryInterface
{
    public function supports(#[\SensitiveParameter] string $dsn): bool
    {
        return str_starts_with($dsn, 'redis://');
    }

    public function createStore(#[\SensitiveParameter] string $dsn): StoreInterface
    {
        $parts = parse_url($dsn);
        if (false === $parts || !isset($parts['host'])) {
            throw new \InvalidArgumentException('Invalid Redis DSN.');
        }
        parse_str($parts['query'] ?? '', $query);
        $timeout = is_numeric($query['timeout'] ?? null) ? (float) $query['timeout'] : 0.25;
        $parameters = [
            'scheme' => 'tcp',
            'host' => $parts['host'],
            'port' => $parts['port'] ?? 6379,
            'database' => isset($parts['path']) && '' !== trim($parts['path'], '/') ? (int) trim($parts['path'], '/') : 0,
            'timeout' => $timeout,
            'read_write_timeout' => $timeout,
        ];
        // One connection per php-fpm worker instead of one per request. Without it a busy host runs out of ephemeral ports.
        if (filter_var($query['persistent'] ?? false, \FILTER_VALIDATE_BOOLEAN)) {
            $parameters['persistent'] = true;
        }
        $secret = $parts['pass'] ?? $parts['user'] ?? null;
        if (null !== $secret) {
            $parameters['password'] = rawurldecode($secret);
        }

        return new RedisStore(
            new Client($parameters),
            is_numeric($query['ttl'] ?? null) ? (int) $query['ttl'] : 3600,
            \is_string($query['prefix'] ?? null) ? $query['prefix'] : 'recorder:',
            is_numeric($query['breaker'] ?? null) ? (int) $query['breaker'] : 5,
        );
    }
}
