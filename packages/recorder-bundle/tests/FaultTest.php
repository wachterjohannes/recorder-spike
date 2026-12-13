<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Recorder\Bundle\EventListener\RequestListener;
use Recorder\Recorder;
use Recorder\Sampler;
use Recorder\Store\Criteria;
use Recorder\Store\FilesystemStore;
use Recorder\Store\Gate;
use Recorder\Store\StoreInterface;
use Recorder\Trace;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Failures inside Recorder must never reach the user (findings plan, "Failures inside Recorder").
 */
final class FaultTest extends TestCase
{
    private HttpKernelInterface $kernel;
    private string $dir;

    protected function setUp(): void
    {
        $this->kernel = $this->createStub(HttpKernelInterface::class);
        $this->dir = sys_get_temp_dir().'/recorder-fault-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }

    public function testStoreThatThrowsDoesNotBreakAndDoesNotLeakState(): void
    {
        $recorder = new Recorder();
        $listener = new RequestListener($recorder, static fn (): StoreInterface => new FaultyStore('throw'));

        $this->handleRequest($listener, '/a');
        $this->handleRequest($listener, '/b');

        self::assertFalse($recorder->isRecording());
        $recorder->startTrace('http', 'next')->end();
        $next = $recorder->finish();
        self::assertNotNull($next);
        self::assertCount(1, $next->spans, 'no span of the failed traces is left');
    }

    public function testStoreFactoryThatThrowsDoesNotBreak(): void
    {
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => throw new \RuntimeException('bad dsn'));

        $this->handleRequest($listener, '/a');
        $this->addToAssertionCount(1);
    }

    public function testFailureLogIsRateLimited(): void
    {
        $logger = new class extends AbstractLogger {
            public int $count = 0;

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                ++$this->count;
            }
        };
        $this->resetRateLimit();
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => new FaultyStore('throw'), $logger);

        for ($i = 0; $i < 25; ++$i) {
            $this->handleRequest($listener, '/x'.$i);
        }

        self::assertSame(1, $logger->count);
    }

    public function testReadOnlyDirectoryIsLoggedOnceAndNeverBreaksTheRequest(): void
    {
        $dir = sys_get_temp_dir().'/recorder-ro-'.bin2hex(random_bytes(4));
        mkdir($dir, 0o755);
        chmod($dir, 0o555);
        if (is_writable($dir)) {
            rmdir($dir);
            self::markTestSkipped('The directory stays writable (running as root?).');
        }
        $logger = new class extends AbstractLogger {
            public int $count = 0;

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                ++$this->count;
            }
        };
        Gate::reset('log');
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => new FilesystemStore($dir), $logger);

        for ($i = 0; $i < 10; ++$i) {
            $this->handleRequest($listener, '/ro'.$i);
        }

        self::assertSame(1, $logger->count);
        chmod($dir, 0o755);
        rmdir($dir);
    }

    public function testStoreThatGarbagesDoesNotBreak(): void
    {
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => new FaultyStore('garbage'));

        $this->handleRequest($listener, '/a');
        $this->addToAssertionCount(1);
    }

    public function testSlowStoreOnlyCostsItsOwnTime(): void
    {
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => new FaultyStore('sleep'));

        $start = microtime(true);
        $this->handleRequest($listener, '/a');

        self::assertGreaterThan(0.09, microtime(true) - $start);
        self::assertLessThan(0.5, microtime(true) - $start);
    }

    public function testSamplingKeepsErrorsAndDropsTheRest(): void
    {
        $store = new FilesystemStore($this->dir);
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => $store, sampler: new Sampler(0.0));

        $this->handleRequest($listener, '/ok');
        $this->handleRequest($listener, '/bad', 500);

        $found = $store->find(new Criteria());
        self::assertCount(1, $found);
        self::assertSame('error', $found[0]['status']);
    }

    public function testIgnoredPathsGetNoRecording(): void
    {
        $store = new FilesystemStore($this->dir);
        $recorder = new Recorder();
        $listener = new RequestListener($recorder, static fn (): StoreInterface => $store, ignorePaths: ['#^/health$#']);

        $this->handleRequest($listener, '/health');
        $this->handleRequest($listener, '/page');

        $found = $store->find(new Criteria());
        self::assertCount(1, $found);
    }

    public function testFatalErrorStillWritesTheTrace(): void
    {
        $root = \dirname(__DIR__, 3);
        $process = proc_open([\PHP_BINARY, '-n', __DIR__.'/Fixtures/fatal.php', $root, $this->dir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        $found = (new FilesystemStore($this->dir))->find(new Criteria());
        self::assertCount(1, $found, 'the crashed request left a trace');
        self::assertSame('error', $found[0]['status']);
        $trace = (new FilesystemStore($this->dir))->read($found[0]['traceId']);
        self::assertNotNull($trace);
        self::assertTrue($trace['spans'][0]['attributes']['recorder.incomplete'] ?? false);
        self::assertSame('php.fatal_error', $trace['spans'][0]['attributes']['exception.type']);
        self::assertArrayNotHasKey('exception.message', $trace['spans'][0]['attributes']);
    }

    public function testFiftyWorkersAppendToOneFile(): void
    {
        $root = \dirname(__DIR__, 3);
        $procs = [];
        for ($w = 0; $w < 50; ++$w) {
            $proc = proc_open([\PHP_BINARY, '-n', __DIR__.'/Fixtures/append.php', $root, $this->dir, '5'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w]);
            self::assertIsResource($proc);
            $procs[] = $proc;
        }
        foreach ($procs as $w => $p) {
            stream_get_contents($pipes[$w][1]);
            stream_get_contents($pipes[$w][2]);
            proc_close($p);
        }

        $files = glob($this->dir.'/*.ndjson') ?: [];
        self::assertCount(1, $files);
        $lines = array_filter(file($files[0], \FILE_IGNORE_NEW_LINES) ?: []);
        self::assertCount(250, $lines);
        foreach ($lines as $line) {
            self::assertIsArray(json_decode($line, true), 'every line parses');
        }
    }

    private function handleRequest(RequestListener $listener, string $path, int $status = 200): void
    {
        $request = Request::create($path);
        $listener->onRequest(new RequestEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $response = new Response('', $status);
        $listener->onResponse(new ResponseEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $listener->onTerminate(new TerminateEvent($this->kernel, $request, $response));
    }

    private function resetRateLimit(): void
    {
        Gate::reset('log');
    }
}

final class FaultyStore implements StoreInterface
{
    public function __construct(private readonly string $mode)
    {
    }

    public function write(Trace $trace): void
    {
        match ($this->mode) {
            'throw' => throw new \RuntimeException('store is down'),
            'sleep' => usleep(100_000),
            'garbage' => throw new \TypeError('garbage'),
            default => null,
        };
    }

    public function find(Criteria $criteria): array
    {
        return [];
    }

    public function read(string $traceId): ?array
    {
        return null;
    }

    public function purge(): void
    {
    }
}
