<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Bundle\Cache\RecorderCacheAdapter;
use Recorder\Bundle\Message\ExportTraceMessage;
use Recorder\Bundle\Tests\Fixtures\InstrumentedKernel;
use Recorder\Bundle\Tests\Fixtures\PingMessage;
use Recorder\Store\Criteria;
use Recorder\Store\FilesystemStore;
use Recorder\Store\Gate;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Worker;

/**
 * Console, Messenger, Cache, Mailer, Twig and Security, each through a real kernel.
 */
final class InstrumentationTest extends TestCase
{
    private string $dir;
    private ?InstrumentedKernel $kernel = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/recorder-instr-'.bin2hex(random_bytes(4));
        Gate::reset('log');
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        (new Filesystem())->remove($this->dir);
    }

    public function testCacheCountsOnTheRootSpanAndOpensASpanOnlyForAMiss(): void
    {
        $trace = $this->request('/cache');

        self::assertSame(1, $trace['spans'][0]['attributes']['recorder.cache.cache.app.misses']);
        self::assertSame(1, $trace['spans'][0]['attributes']['recorder.cache.cache.app.hits']);
        $miss = $this->spans($trace, 'cache miss cache.app');
        self::assertCount(1, $miss);
        self::assertArrayNotHasKey('recorder.cache.key', $miss[0]['attributes']);
        self::assertStringNotContainsString('user.4711.secret', json_encode($trace, \JSON_THROW_ON_ERROR));
    }

    public function testCacheKeyIsKeptAtFull(): void
    {
        $trace = $this->request('/cache', level: 'full');

        self::assertSame('user.4711.secret', $this->spans($trace, 'cache miss cache.app')[0]['attributes']['recorder.cache.key']);
    }

    public function testSystemPoolsAreNotWrapped(): void
    {
        $container = $this->boot()->getContainer();

        self::assertInstanceOf(RecorderCacheAdapter::class, $container->get('test.cache.app'));
        self::assertNotInstanceOf(RecorderCacheAdapter::class, $container->get('test.cache.system'));
    }

    public function testRecordersOwnExportMessageIsNeverTraced(): void
    {
        $bus = $this->boot()->getContainer()->get('test.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        try {
            $bus->dispatch(new Envelope(new ExportTraceMessage('0af7651916cd43dd8448eb211c80319c'), [new ReceivedStamp('async')]));
        } catch (NoHandlerForMessageException) {
            // No exporter is configured in this kernel, so nothing handles the message.
        }

        self::assertSame([], $this->traces('messenger'));
    }

    public function testMailIsOneClientSpanWithoutAddressesAtMinimal(): void
    {
        $trace = $this->request('/mail');

        $mail = $this->spans($trace, 'send mail');
        self::assertCount(1, $mail);
        self::assertSame('client', $mail[0]['kind']);
        self::assertSame(1, $mail[0]['attributes']['recorder.mailer.recipients']);
        $json = json_encode($trace, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret@example.com', $json);
        self::assertStringNotContainsString('Secret subject', $json);
    }

    public function testMailSubjectAndRecipientAreKeptAtFull(): void
    {
        $mail = $this->spans($this->request('/mail', level: 'full'), 'send mail')[0];

        self::assertSame('Secret subject', $mail['attributes']['recorder.mailer.subject']);
        self::assertSame('secret@example.com', $mail['attributes']['recorder.mailer.to']);
    }

    public function testEveryRenderedTemplateIsASpanAndTheIncludeIsItsChild(): void
    {
        $trace = $this->request('/render');

        $page = $this->spans($trace, 'render page.html.twig');
        $part = $this->spans($trace, 'render part.html.twig');
        self::assertCount(1, $page);
        self::assertCount(1, $part);
        self::assertSame($page[0]['spanId'], $part[0]['parentId']);
    }

    public function testDispatchIsAProducerSpanAndTheWorkerWritesALinkedTrace(): void
    {
        $request = $this->request('/dispatch');

        $dispatch = $this->spans($request, 'dispatch '.PingMessage::class);
        self::assertCount(1, $dispatch);
        self::assertSame('producer', $dispatch[0]['kind']);
        self::assertSame('async', $dispatch[0]['attributes']['messaging.destination.name']);
        self::assertFalse($dispatch[0]['attributes']['symfony.messenger.handled']);

        $this->consume();

        $traces = $this->traces('messenger');
        self::assertCount(1, $traces);
        $root = $traces[0]['spans'][0];
        self::assertSame('process '.PingMessage::class, $root['name']);
        self::assertSame('consumer', $root['kind']);
        self::assertSame('async', $root['attributes']['messaging.destination.name']);
        self::assertSame($request['traceId'], $root['attributes']['recorder.link.trace_id']);
        self::assertSame($dispatch[0]['spanId'], $root['attributes']['recorder.link.span_id']);
        // What the handler does lands in the trace of the worker.
        self::assertCount(1, $this->spans($traces[0], 'SELECT'));
    }

    public function testAFailingHandlerMarksTheTraceWithTheCauseAndNoMessageAtMinimal(): void
    {
        $bus = $this->boot()->getContainer()->get('test.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new PingMessage(fail: true));

        $this->consume();

        $traces = $this->traces('messenger');
        self::assertCount(1, $traces);
        self::assertSame('error', $traces[0]['status']);
        self::assertSame(\DomainException::class, $traces[0]['spans'][0]['attributes']['exception.type']);
        self::assertStringNotContainsString('secret@example.com', json_encode($traces[0], \JSON_THROW_ON_ERROR));
    }

    public function testACommandIsATraceNamedAfterTheCommandWithoutItsArguments(): void
    {
        $this->boot();
        self::assertSame(0, $this->runCommand(['command' => 'app:ping', 'who' => 'secret@example.com']));

        $traces = $this->traces('console');
        self::assertCount(1, $traces);
        self::assertSame('app:ping', $traces[0]['spans'][0]['name']);
        self::assertSame(0, $traces[0]['spans'][0]['attributes']['process.exit.code']);
        self::assertCount(1, $this->spans($traces[0], 'SELECT'));
        self::assertStringNotContainsString('secret@example.com', json_encode($traces[0], \JSON_THROW_ON_ERROR));
    }

    public function testAFailingCommandIsAnErrorTrace(): void
    {
        $this->boot();
        self::assertSame(1, $this->runCommand(['command' => 'app:ping', '--fail' => true]));

        $traces = $this->traces('console');
        self::assertSame('error', $traces[0]['status']);
        self::assertSame(1, $traces[0]['spans'][0]['attributes']['process.exit.code']);
    }

    public function testIgnoredCommandsWriteNothing(): void
    {
        $this->boot();
        $this->runCommand(['command' => 'list']);

        self::assertSame([], $this->traces('console'));
    }

    public function testASuccessfulLoginIsASpanWithoutTheUserAtMinimal(): void
    {
        $trace = $this->request('/admin/page', ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'pw']);

        self::assertSame(200, $trace['spans'][0]['attributes']['http.response.status_code']);
        $auth = $this->spans($trace, 'authenticate');
        self::assertCount(1, $auth);
        self::assertSame('main', $auth[0]['attributes']['symfony.security.firewall']);
        self::assertSame('success', $auth[0]['attributes']['recorder.security.result']);
        self::assertArrayNotHasKey('user.id', $auth[0]['attributes']);
    }

    public function testTheUserIsKeptAtFull(): void
    {
        $trace = $this->request('/admin/page', ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'pw'], 'full');

        self::assertSame('admin', $this->spans($trace, 'authenticate')[0]['attributes']['user.id']);
    }

    public function testAFailedLoginSaysWhyWithoutTheUserName(): void
    {
        $trace = $this->request('/admin/page', ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'wrong']);

        self::assertSame(401, $trace['spans'][0]['attributes']['http.response.status_code']);
        $auth = $this->spans($trace, 'authenticate')[0];
        self::assertSame('failure', $auth['attributes']['recorder.security.result']);
        self::assertStringContainsString('BadCredentialsException', $auth['attributes']['recorder.security.failure']);
    }

    public function testAccessDeniedIsMarkedOnTheRootSpan(): void
    {
        $trace = $this->request('/admin/page', ['PHP_AUTH_USER' => 'member', 'PHP_AUTH_PW' => 'pw']);

        self::assertSame(403, $trace['spans'][0]['attributes']['http.response.status_code']);
        self::assertTrue($trace['spans'][0]['attributes']['recorder.security.access_denied']);
        // A 403 is an answer, not a failure of the application.
        self::assertSame('ok', $trace['status']);
    }

    public function testARequestWithoutCredentialsHasNoAuthenticationSpan(): void
    {
        self::assertSame([], $this->spans($this->request('/cache'), 'authenticate'));
    }

    public function testEveryInstrumentationCanBeSwitchedOff(): void
    {
        $off = ['console' => false, 'messenger' => false, 'cache' => false, 'mailer' => false, 'twig' => false, 'security' => false];
        foreach (['/cache', '/mail', '/render', '/dispatch'] as $path) {
            $trace = $this->request($path, instrument: $off);
            self::assertCount(1, $trace['spans'], $path);
            self::assertSame([], array_filter(array_keys($trace['spans'][0]['attributes']), static fn (int|string $k): bool => \is_string($k) && str_starts_with($k, 'recorder.cache.')));
        }
        $this->runCommand(['command' => 'app:ping']);
        self::assertSame([], $this->traces('console'));
    }

    /**
     * @param array<string, string> $server
     * @param array<string, bool>   $instrument
     *
     * @return array<string, mixed>
     */
    private function request(string $path, array $server = [], string $level = 'minimal', array $instrument = []): array
    {
        $kernel = $this->boot($level, $instrument);
        $request = Request::create($path, server: $server);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $traces = $this->traces('http');
        $last = end($traces);
        self::assertIsArray($last, 'no trace for '.$path);

        return $last;
    }

    /**
     * @param array<string, bool> $instrument
     */
    private function boot(string $level = 'minimal', array $instrument = []): InstrumentedKernel
    {
        $this->kernel?->shutdown();
        $kernel = $this->kernel = new InstrumentedKernel($this->dir, $level, $instrument);
        $kernel->boot();

        return $kernel;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(array $input): int
    {
        $application = new Application($this->kernel ?? $this->boot());
        $application->setAutoExit(false);

        return $application->run(new ArrayInput($input), new NullOutput());
    }

    private function consume(): void
    {
        $container = ($this->kernel ?? $this->boot())->getContainer();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $bus = $container->get('test.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $receiver = $container->get('test.async');
        self::assertInstanceOf(\Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface::class, $receiver);
        try {
            (new Worker(['async' => $receiver], $bus, $dispatcher))->run();
        } catch (\Throwable) {
            // Without the failure listeners of the framework the worker rethrows what the handler threw.
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function traces(string $type): array
    {
        $store = new FilesystemStore($this->dir.'/recorder');

        $traces = [];
        // Oldest first: find() returns the newest first.
        foreach (array_reverse($store->find(new Criteria(type: $type, limit: 100))) as $summary) {
            $trace = $store->read($summary['traceId']);
            if (null !== $trace) {
                $traces[] = $trace;
            }
        }

        return $traces;
    }

    /**
     * @param array<string, mixed> $trace
     *
     * @return list<array<string, mixed>>
     */
    private function spans(array $trace, string $name): array
    {
        return array_values(array_filter($trace['spans'], static fn (array $span): bool => $name === $span['name']));
    }
}
