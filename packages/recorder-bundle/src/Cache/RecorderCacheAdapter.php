<?php

declare(strict_types=1);

namespace Recorder\Bundle\Cache;

use Psr\Cache\CacheItemInterface;
use Recorder\Level;
use Recorder\RecorderInterface;
use Recorder\SpanKind;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\ResettableInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\NamespacedPoolInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A cache hit takes microseconds, a span costs about as much. So hits, misses, writes and deletes are only counted,
 * as attributes of the root span. A span is opened for the one expensive case: a miss that computes the value.
 */
final class RecorderCacheAdapter implements AdapterInterface, CacheInterface, NamespacedPoolInterface, PruneableInterface, ResettableInterface
{
    public function __construct(
        private readonly AdapterInterface $pool,
        private readonly RecorderInterface $recorder,
        private readonly string $name,
    ) {
    }

    /**
     * @param array<mixed>|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        if (!$this->pool instanceof CacheInterface) {
            throw new \BadMethodCallException(\sprintf('Cache pool "%s" does not implement "%s".', $this->name, CacheInterface::class));
        }
        if (!$this->recorder->isRecording()) {
            return $this->pool->get($key, $callback, $beta, $metadata);
        }
        $computed = false;
        $wrapped = function (ItemInterface $item, bool &$save) use ($callback, $key, &$computed): mixed {
            $computed = true;
            $attributes = ['recorder.cache.pool' => $this->name];
            // Keys often carry ids or e-mail addresses.
            if (Level::Full === $this->recorder->level()) {
                $attributes['recorder.cache.key'] = $key;
            }
            $span = $this->recorder->startSpan('cache miss '.$this->name, SpanKind::Internal, $attributes);
            try {
                return $callback($item, $save);
            } finally {
                $span->end();
            }
        };
        try {
            return $this->pool->get($key, $wrapped, $beta, $metadata);
        } finally {
            $this->count($computed ? 'misses' : 'hits');
        }
    }

    public function delete(string $key): bool
    {
        $this->count('deletes');

        return $this->pool instanceof CacheInterface ? $this->pool->delete($key) : $this->pool->deleteItem($key);
    }

    public function getItem(mixed $key): CacheItem
    {
        $item = $this->pool->getItem($key);
        $this->count($item->isHit() ? 'hits' : 'misses');

        return $item;
    }

    public function getItems(array $keys = []): iterable
    {
        foreach ($this->pool->getItems($keys) as $key => $item) {
            $this->count($item->isHit() ? 'hits' : 'misses');
            yield $key => $item;
        }
    }

    public function hasItem(mixed $key): bool
    {
        return $this->pool->hasItem($key);
    }

    public function clear(string $prefix = ''): bool
    {
        return $this->pool->clear($prefix);
    }

    public function deleteItem(mixed $key): bool
    {
        $this->count('deletes');

        return $this->pool->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        $this->count('deletes', \count($keys));

        return $this->pool->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        $this->count('writes');

        return $this->pool->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        $this->count('writes');

        return $this->pool->saveDeferred($item);
    }

    public function commit(): bool
    {
        return $this->pool->commit();
    }

    public function prune(): bool
    {
        return $this->pool instanceof PruneableInterface && $this->pool->prune();
    }

    public function reset(): void
    {
        if ($this->pool instanceof ResetInterface) {
            $this->pool->reset();
        }
    }

    public function withSubNamespace(string $namespace): static
    {
        if (!$this->pool instanceof NamespacedPoolInterface) {
            throw new \BadMethodCallException(\sprintf('Cache pool "%s" does not implement "%s".', $this->name, NamespacedPoolInterface::class));
        }

        return new self($this->pool->withSubNamespace($namespace), $this->recorder, $this->name);
    }

    private function count(string $what, int $by = 1): void
    {
        $root = $this->recorder->spans()[0] ?? null;
        if (null === $root) {
            return;
        }
        $key = 'recorder.cache.'.$this->name.'.'.$what;
        $root->setAttribute($key, (int) ($root->attributes()[$key] ?? 0) + $by);
    }
}
