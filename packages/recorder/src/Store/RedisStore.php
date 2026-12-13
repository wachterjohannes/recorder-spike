<?php

declare(strict_types=1);

namespace Recorder\Store;

use Predis\ClientInterface;
use Recorder\Summary;
use Recorder\Trace;

/**
 * Prod store. A TTL per trace, a sorted set as index, one pipeline per write.
 * Keys: {prefix}t:{id} trace, {prefix}s:{id} summary, {prefix}i index (score = start in ms).
 */
final class RedisStore implements StoreInterface
{
    private const SCAN_CAP = 500;
    /** With a filter the newest ids are scanned deeper, otherwise an old error is invisible behind 500 good requests. */
    private const FILTER_SCAN_CAP = 5000;

    /** @var float process wide, because under php-fpm every request builds a new store. Writes are skipped until then. */
    private static float $openUntil = 0.0;

    public function __construct(
        private readonly ClientInterface $redis,
        private readonly int $ttl = 3600,
        private readonly string $prefix = 'recorder:',
        private readonly float $breakerSeconds = 5.0,
    ) {
    }

    /**
     * After a failed write the store skips writes for $breakerSeconds in this process.
     * Without it every request of a worker would wait for the connect or read timeout while Redis is down.
     */
    public function write(Trace $trace): void
    {
        if (microtime(true) < self::$openUntil) {
            return;
        }
        try {
            $this->doWrite($trace);
        } catch (\Throwable $e) {
            self::$openUntil = microtime(true) + $this->breakerSeconds;

            throw $e;
        }
    }

    private function doWrite(Trace $trace): void
    {
        $data = $trace->toArray();
        $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR;
        $json = json_encode($data, $flags);
        $summary = json_encode(Summary::of($data) + ['_start' => $data['start']], $flags);
        if (false === $json || false === $summary) {
            throw new \RuntimeException('Cannot encode trace: '.json_last_error_msg());
        }
        $id = $trace->traceId;
        $startMs = intdiv($trace->startUnixNano, 1_000_000);
        $summaryToken = Summary::of($data)['profile']['token'] ?? null;
        $this->redis->pipeline(function ($pipe) use ($id, $json, $summary, $startMs, $summaryToken): void {
            $pipe->set($this->prefix.'t:'.$id, $json, 'EX', $this->ttl);
            $pipe->set($this->prefix.'s:'.$id, $summary, 'EX', $this->ttl);
            $token = $summaryToken;
            if (null !== $token) {
                $pipe->set($this->prefix.'p:'.$token, $id, 'EX', $this->ttl);
            }
            $pipe->zadd($this->prefix.'i', [$id => $startMs]);
            $pipe->zremrangebyscore($this->prefix.'i', '-inf', (string) ($startMs - $this->ttl * 1000));
        });
    }

    public function find(Criteria $criteria): array
    {
        if (null !== $criteria->profileToken) {
            $id = $this->redis->get($this->prefix.'p:'.$criteria->profileToken);
            $row = \is_string($id) ? $this->redis->get($this->prefix.'s:'.$id) : null;
            $summary = \is_string($row) ? json_decode($row, true) : null;
            if (!\is_array($summary)) {
                return [];
            }
            unset($summary['_start']);

            return [$summary];
        }
        $min = null !== $criteria->since ? (string) ($criteria->since->getTimestamp() * 1000) : '-inf';
        /** @var list<string> $ids */
        $ids = $this->redis->zrevrangebyscore($this->prefix.'i', '+inf', $min, ['limit' => [0, $this->hasFilter($criteria) ? self::FILTER_SCAN_CAP : self::SCAN_CAP]]);
        if ([] === $ids) {
            return [];
        }
        /** @var list<string|null> $rows */
        $rows = $this->redis->mget(array_map(fn (string $id): string => $this->prefix.'s:'.$id, $ids));
        $result = [];
        foreach ($rows as $row) {
            if (!\is_string($row)) {
                continue;
            }
            $summary = json_decode($row, true);
            if (!\is_array($summary) || !$this->matches($summary, $criteria)) {
                continue;
            }
            unset($summary['_start']);
            $result[] = $summary;
            if (\count($result) >= $criteria->limit) {
                break;
            }
        }

        return $result;
    }

    public function read(string $traceId): ?array
    {
        $json = $this->redis->get($this->prefix.'t:'.$traceId);
        if (!\is_string($json)) {
            return null;
        }
        $trace = json_decode($json, true);

        return \is_array($trace) ? $trace : null;
    }

    public function purge(): void
    {
        /** @var list<string> $ids */
        $ids = $this->redis->zrange($this->prefix.'i', 0, -1);
        foreach (array_chunk($ids, 200) as $chunk) {
            $keys = [];
            foreach ($chunk as $id) {
                $keys[] = $this->prefix.'t:'.$id;
                $keys[] = $this->prefix.'s:'.$id;
            }
            $this->redis->del($keys);
        }
        foreach ($this->redis->keys($this->prefix.'p:*') as $key) {
            $this->redis->del([$key]);
        }
        $this->redis->del([$this->prefix.'i']);
    }

    private function hasFilter(Criteria $c): bool
    {
        return null !== $c->type || null !== $c->status || null !== $c->slowerThanMs || null !== $c->route;
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function matches(array $summary, Criteria $criteria): bool
    {
        if (null !== $criteria->profileToken && ($summary['profile']['token'] ?? null) !== $criteria->profileToken) {
            return false;
        }
        if (null !== $criteria->type && $summary['type'] !== $criteria->type) {
            return false;
        }
        if (null !== $criteria->status && $summary['status'] !== $criteria->status) {
            return false;
        }
        if (null !== $criteria->slowerThanMs && $summary['duration_ms'] < $criteria->slowerThanMs) {
            return false;
        }
        if (null !== $criteria->route && !str_contains((string) ($summary['route'] ?? '').' '.$summary['name'], $criteria->route)) {
            return false;
        }

        return true;
    }
}
