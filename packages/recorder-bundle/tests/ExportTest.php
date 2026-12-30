<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Recorder\Bundle\EventListener\RequestListener;
use Recorder\Bundle\Export\ExportDispatcher;
use Recorder\Bundle\Export\ExportTraceHandler;
use Recorder\Bundle\Message\ExportTraceMessage;
use Recorder\Bundle\Tests\Fixtures\TestKernel;
use Recorder\Export\ExporterInterface;
use Recorder\Recorder;
use Recorder\Store\FilesystemStore;
use Recorder\Store\Gate;
use Recorder\Store\StoreInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * Exporters follow the Mailer: directly without a bus, as a message with one.
 */
final class ExportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/recorder-export-'.bin2hex(random_bytes(4));
        Gate::reset('log');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testWithoutBusTheTraceIsExportedInsideTheRequest(): void
    {
        $exporter = new CollectingExporter();
        $listener = new RequestListener(new Recorder(), fn (): StoreInterface => new FilesystemStore($this->dir), exports: new ExportDispatcher([$exporter]));

        $this->handleRequest($listener);

        self::assertCount(1, $exporter->traces);
        self::assertSame('http', $exporter->traces[0]['type']);
        self::assertCount(1, $exporter->traces[0]['spans']);
    }

    public function testWithBusOnlyTheTraceIdIsDispatched(): void
    {
        $exporter = new CollectingExporter();
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $messages = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->messages[] = $message;

                return new Envelope($message);
            }
        };
        $store = new FilesystemStore($this->dir);
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => $store, exports: new ExportDispatcher([$exporter], $bus));

        $this->handleRequest($listener);

        self::assertSame([], $exporter->traces, 'nothing is exported inside the request');
        self::assertCount(1, $bus->messages);
        self::assertInstanceOf(ExportTraceMessage::class, $bus->messages[0]);
        self::assertNotNull($store->read($bus->messages[0]->traceId), 'the store was written before the message left');
    }

    public function testHandlerReadsTheTraceFromTheStoreAndExportsIt(): void
    {
        $exporter = new CollectingExporter();
        $store = new FilesystemStore($this->dir);
        $handler = new ExportTraceHandler(new ExportDispatcher([$exporter]), static fn (): StoreInterface => $store);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([ExportTraceMessage::class => [$handler]]))]);
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => $store, exports: new ExportDispatcher([$exporter], $bus));

        $this->handleRequest($listener);

        self::assertCount(1, $exporter->traces);
        self::assertSame($store->read($exporter->traces[0]['traceId']), $exporter->traces[0]);
    }

    public function testHandlerSkipsATraceThatLeftTheStore(): void
    {
        $exporter = new CollectingExporter();
        $handler = new ExportTraceHandler(new ExportDispatcher([$exporter]), fn (): StoreInterface => new FilesystemStore($this->dir));

        $handler(new ExportTraceMessage('00000000000000000000000000000000'));

        self::assertSame([], $exporter->traces);
    }

    public function testOneFailingExporterDoesNotStopTheOthersNorTheRequest(): void
    {
        $second = new CollectingExporter();
        $failing = new class implements ExporterInterface {
            public function export(array $traces): void
            {
                throw new \RuntimeException('backend is down');
            }
        };
        $listener = new RequestListener(new Recorder(), fn (): StoreInterface => new FilesystemStore($this->dir), exports: new ExportDispatcher([$failing, $second]));

        $this->handleRequest($listener);

        self::assertCount(1, $second->traces);
    }

    public function testExportStillRunsWhenTheStoreFails(): void
    {
        $exporter = new CollectingExporter();
        $listener = new RequestListener(new Recorder(), static fn (): StoreInterface => throw new \RuntimeException('bad dsn'), exports: new ExportDispatcher([$exporter]));

        $this->handleRequest($listener);

        self::assertCount(1, $exporter->traces);
    }

    public function testBundleWiresExportersFromDsnsAndAnUnreachableBackendDoesNotBreakTheResponse(): void
    {
        $endpoint = 'http://127.0.0.1:9/v1/traces';
        Gate::reset('otlp-breaker:'.$endpoint);
        $kernel = new TestKernel($this->dir, exporters: ['otlp://127.0.0.1:9?timeout=0.2']);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        self::assertInstanceOf(ExportDispatcher::class, $container->get('recorder.export.dispatcher'));

        $request = Request::create('/nplus1');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(Gate::isTripped('otlp-breaker:'.$endpoint, 5), 'the failed export tripped the breaker');
        Gate::reset('otlp-breaker:'.$endpoint);
        $kernel->shutdown();
    }

    public function testWithoutExportersNothingIsRegistered(): void
    {
        $kernel = new TestKernel($this->dir);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        self::assertFalse($container->has('recorder.export.dispatcher'));
        $kernel->shutdown();
    }

    private function handleRequest(RequestListener $listener): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/a');
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $response = new Response();
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $listener->onTerminate(new TerminateEvent($kernel, $request, $response));
    }
}

final class CollectingExporter implements ExporterInterface
{
    /** @var list<array<string, mixed>> */
    public array $traces = [];

    public function export(array $traces): void
    {
        array_push($this->traces, ...$traces);
    }
}
