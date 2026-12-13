<?php

declare(strict_types=1);

namespace Recorder\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Recorder;
use Recorder\Store\Criteria;
use Recorder\Store\FilesystemStore;
use Recorder\Store\StoreFactory;
use Recorder\Trace;

final class FilesystemStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/recorder-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }

    public function testWritesOneLinePerTraceAndReadsItBack(): void
    {
        $store = StoreFactory::fromDsn('file://'.$this->dir);
        $first = $this->trace('GET /a');
        $second = $this->trace('GET /b', true);
        $store->write($first);
        $store->write($second);

        $files = glob($this->dir.'/*.ndjson') ?: [];
        self::assertCount(1, $files);
        self::assertCount(2, array_filter(file($files[0], \FILE_IGNORE_NEW_LINES) ?: []));
        $read = $store->read($second->traceId);
        self::assertSame('GET /b', $read['spans'][0]['name'] ?? null);
        self::assertNull($store->read(str_repeat('0', 32)));
    }

    public function testFindFilters(): void
    {
        $store = new FilesystemStore($this->dir);
        $store->write($this->trace('GET /ok'));
        $store->write($this->trace('GET /bad', true));

        self::assertCount(2, $store->find(new Criteria()));
        $errors = $store->find(new Criteria(status: 'error'));
        self::assertCount(1, $errors);
        self::assertSame('GET /bad', $errors[0]['name']);
        self::assertCount(0, $store->find(new Criteria(slowerThanMs: 10_000)));
        self::assertCount(1, $store->find(new Criteria(limit: 1)));
    }

    public function testInvalidUtf8InAttributesStillWrites(): void
    {
        $store = new FilesystemStore($this->dir);
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET /')->setAttribute('db.query.text', "SELECT '\xB1\x31'")->end();
        $trace = $recorder->finish();
        self::assertInstanceOf(Trace::class, $trace);
        $store->write($trace);

        self::assertNotNull($store->read($trace->traceId));
    }

    public function testUnknownDsnIsRejectedWithoutLeakingIt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^((?!secret).)*$/s');
        StoreFactory::fromDsn('memcached://secret@host');
    }

    public function testPurgeAndRetention(): void
    {
        $store = new FilesystemStore($this->dir, 2);
        @mkdir($this->dir, 0o775, true);
        file_put_contents($this->dir.'/traces-'.gmdate('Ymd', time() - 10 * 86400).'.ndjson', "\n{}");
        file_put_contents($this->dir.'/traces-'.gmdate('Ymd', time() - 86400).'.ndjson', "\n{}");

        $store->write($this->trace('GET /today'));

        self::assertCount(2, glob($this->dir.'/*.ndjson') ?: [], 'the 10 day old file is gone');
        $store->purge();
        self::assertCount(0, $store->find(new Criteria()));
    }

    public function testATruncatedLineDoesNotSwallowTheNextTrace(): void
    {
        $store = new FilesystemStore($this->dir);
        $first = $this->trace('GET /first');
        $store->write($first);
        $file = (glob($this->dir.'/*.ndjson') ?: [])[0];
        file_put_contents($file, "\n".'{"traceId":"cut off', \FILE_APPEND);
        $second = $this->trace('GET /second');
        $store->write($second);

        self::assertNotNull($store->read($first->traceId));
        self::assertNotNull($store->read($second->traceId));
    }

    private function trace(string $name, bool $error = false): Trace
    {
        $recorder = new Recorder();
        $root = $recorder->startTrace('http', $name);
        if ($error) {
            $root->setError('x');
        }
        $root->end();
        $trace = $recorder->finish();
        self::assertInstanceOf(Trace::class, $trace);

        return $trace;
    }
}
