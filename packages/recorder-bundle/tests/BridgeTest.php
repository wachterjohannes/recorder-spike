<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Bridge\Otlp\OtlpExporter;
use Recorder\Bridge\Redis\RedisStore;
use Recorder\Bundle\Tests\Fixtures\MemoryBridge;
use Recorder\Bundle\Tests\Fixtures\TestKernel;
use Recorder\Export\ExporterFactory;
use Recorder\Store\FilesystemStoreFactory;
use Recorder\Store\StoreFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * Stores and exporters come from packages of their own. The core only knows their factories.
 */
final class BridgeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/recorder-bridge-'.bin2hex(random_bytes(4));
        MemoryBridge::$stored = MemoryBridge::$exported = [];
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testAFactoryOfAnotherPackageIsFoundByItsInterface(): void
    {
        $kernel = new TestKernel($this->dir, 'memory://', exporters: ['memory://'], services: [MemoryBridge::class]);
        $kernel->boot();
        $request = Request::create('/hello');
        $kernel->terminate($request, $kernel->handle($request));
        $kernel->shutdown();

        self::assertCount(1, MemoryBridge::$stored);
        self::assertCount(1, MemoryBridge::$exported);
        self::assertSame(array_key_first(MemoryBridge::$stored), MemoryBridge::$exported[0]['traceId']);
    }

    public function testTheInstalledBridgesAreRegistered(): void
    {
        $kernel = new TestKernel($this->dir, 'redis://127.0.0.1:1', exporters: ['otlp://127.0.0.1:1']);
        $kernel->boot();

        self::assertInstanceOf(RedisStore::class, $kernel->getContainer()->get('test.store'));
        self::assertInstanceOf(OtlpExporter::class, ExporterFactory::fromDsn('otlp://127.0.0.1:1'));
        $kernel->shutdown();
    }

    public function testAMissingBridgeNamesThePackageToInstall(): void
    {
        try {
            (new StoreFactory([new FilesystemStoreFactory()]))->createStore('redis://secret@127.0.0.1');
            self::fail('Expected an exception.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('composer require recorder/redis-store', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('composer require recorder/otlp-exporter');
        (new ExporterFactory([]))->createExporter('otlp://127.0.0.1:4318');
    }
}
