<?php

declare(strict_types=1);

namespace Recorder\Bridge\Redis\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Bridge\Redis\RedisStore;
use Recorder\Bridge\Redis\RedisStoreFactory;
use Recorder\Recorder;
use Recorder\Store\Criteria;
use Recorder\Store\Gate;
use Recorder\Trace;

final class RedisStoreTest extends TestCase
{
    private RedisStore $store;
    private string $prefix;
    private bool $reachable = false;

    protected function setUp(): void
    {
        $dsn = getenv('RECORDER_TEST_REDIS') ?: 'redis://127.0.0.1:36261';
        $this->prefix = 'rectest'.bin2hex(random_bytes(3)).':';
        $store = (new RedisStoreFactory())->createStore($dsn.(str_contains($dsn, '?') ? '&' : '?').'prefix='.$this->prefix.'&ttl=60');
        self::assertInstanceOf(RedisStore::class, $store);
        $this->store = $store;
        try {
            $this->store->find(new Criteria());
            $this->reachable = true;
        } catch (\Throwable $e) {
            self::markTestSkipped('Redis not reachable: '.$e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        // tearDown also runs after a skip in setUp.
        if ($this->reachable) {
            $this->store->purge();
        }
    }

    public function testWriteReadFindAndPurge(): void
    {
        $ok = $this->trace('GET ok');
        $bad = $this->trace('GET bad', true);
        $this->store->write($ok);
        $this->store->write($bad);

        self::assertSame('GET bad', $this->store->read($bad->traceId)['spans'][0]['name'] ?? null);
        self::assertCount(2, $this->store->find(new Criteria()));
        $errors = $this->store->find(new Criteria(status: 'error'));
        self::assertCount(1, $errors);
        self::assertSame($bad->traceId, $errors[0]['traceId']);
        self::assertArrayNotHasKey('_start', $errors[0]);
        self::assertCount(1, $this->store->find(new Criteria(limit: 1)));

        $this->store->purge();
        self::assertCount(0, $this->store->find(new Criteria()));
        self::assertNull($this->store->read($ok->traceId));
    }

    public function testEveryKeyHasATtl(): void
    {
        $trace = $this->trace('GET ttl');
        $this->store->write($trace);

        $client = new \Predis\Client(['host' => '127.0.0.1', 'port' => (int) (parse_url(getenv('RECORDER_TEST_REDIS') ?: 'redis://127.0.0.1:36261', \PHP_URL_PORT) ?: 6379)]);
        $ttl = $client->ttl($this->prefix.'t:'.$trace->traceId);
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(60, $ttl);
    }

    public function testSnapshotsSurviveTheRoundTrip(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET /')->end();
        $recorder->addSnapshot('collector.db', ['k' => 'v']);
        $trace = $recorder->finish();
        self::assertInstanceOf(Trace::class, $trace);
        $this->store->write($trace);

        self::assertSame(['k' => 'v'], $this->store->read($trace->traceId)['snapshots'][0]['data'] ?? null);
    }

    public function testDeadRedisFailsFastWithinTheTimeoutAndThenIsSkipped(): void
    {
        Gate::reset('redis-breaker:recorder:');
        $store = (new RedisStoreFactory())->createStore('redis://127.0.0.1:1?timeout=0.2');
        $start = microtime(true);
        try {
            $store->write($this->trace('GET x'));
            self::fail('Expected an exception.');
        } catch (\Throwable) {
        }

        self::assertLessThan(0.6, microtime(true) - $start);

        // the breaker is open: the next write returns at once and does not even try to connect
        $start = microtime(true);
        $store->write($this->trace('GET y'));
        self::assertLessThan(0.01, microtime(true) - $start);
        Gate::reset('redis-breaker:recorder:');
    }

    private function trace(string $name, bool $error = false): Trace
    {
        $recorder = new Recorder();
        $root = $recorder->startTrace('http', $name);
        if ($error) {
            $root->setError();
        }
        $root->end();
        $trace = $recorder->finish();
        self::assertInstanceOf(Trace::class, $trace);

        return $trace;
    }
}
