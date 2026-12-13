<?php

declare(strict_types=1);

namespace Recorder\Store;

final class StoreFactory
{
    public static function fromDsn(string $dsn): StoreInterface
    {
        if (str_starts_with($dsn, 'file://')) {
            $path = substr($dsn, \strlen('file://'));
            parse_str((string) parse_url('x://x?'.(explode('?', $path, 2)[1] ?? ''), \PHP_URL_QUERY), $query);

            return new FilesystemStore(explode('?', $path, 2)[0], is_numeric($query['retention'] ?? null) ? (int) $query['retention'] : 7);
        }

        if (str_starts_with($dsn, 'redis://')) {
            return self::redis($dsn);
        }

        throw new \InvalidArgumentException(\sprintf('Unsupported store DSN "%s".', preg_replace('#://.*#', '://…', $dsn)));
    }

    /**
     * redis://[password@]host[:port][/db]?ttl=3600&timeout=0.25&prefix=recorder:&breaker=5&persistent=0
     * Needs predis/predis. Symfony Cache and Messenger also accept ext-redis and Relay. Not done in the spike.
     */
    private static function redis(#[\SensitiveParameter] string $dsn): RedisStore
    {
        if (!class_exists(\Predis\Client::class)) {
            throw new \LogicException('The Redis store needs the "predis/predis" package.');
        }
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
            new \Predis\Client($parameters),
            is_numeric($query['ttl'] ?? null) ? (int) $query['ttl'] : 3600,
            \is_string($query['prefix'] ?? null) ? $query['prefix'] : 'recorder:',
            is_numeric($query['breaker'] ?? null) ? (int) $query['breaker'] : 5,
        );
    }
}
