<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Recorder\Bundle\Tests\Fixtures\TestKernel;
use Recorder\Cli\Commands;
use Recorder\Store\Criteria;
use Recorder\Store\StoreInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class RecorderBundleTest extends TestCase
{
    private string $dir;
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/recorder-bundle-'.bin2hex(random_bytes(4));
        $this->kernel = new TestKernel($this->dir);
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        (new Filesystem())->remove($this->dir);
    }

    public function testRequestIsRecordedAndFlushedOnTerminate(): void
    {
        $this->request('/nplus1');

        $store = $this->store();
        $summaries = $store->find(new Criteria());
        self::assertCount(1, $summaries);
        $trace = $store->read($summaries[0]['traceId']);
        self::assertNotNull($trace);
        self::assertSame('http', $trace['type']);
        $root = $trace['spans'][0];
        self::assertSame('GET nplus1', $root['name']);
        self::assertArrayNotHasKey('url.path', $root['attributes']);
        self::assertSame(200, $root['attributes']['http.response.status_code']);
        self::assertSame('nplus1', $root['attributes']['symfony.route.name']);
        self::assertStringEndsWith('TestController::nPlusOne', $root['attributes']['code.function.name']);
    }

    public function testEveryQueryAppearsExactlyOnce(): void
    {
        $this->request('/nplus1');

        $trace = $this->onlyTrace();
        // 2 CREATE + 8 INSERT + 1 SELECT article + 8 SELECT comment
        self::assertCount(1 + 2 + 8 + 1 + 8, $trace['spans']);
        $comments = array_filter($trace['spans'], static fn (array $s): bool => str_contains((string) ($s['attributes']['db.query.text'] ?? ''), 'FROM comment'));
        self::assertCount(8, $comments);
        self::assertSame('sqlite', $trace['spans'][1]['attributes']['db.system.name']);
    }

    public function testSqlParametersAreNotRecorded(): void
    {
        $this->request('/nplus1');

        $json = json_encode($this->onlyTrace(), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('"a3"', $json);
        self::assertStringContainsString('WHERE article_id = ?', $json);
    }

    public function testCallerIsRecordedOnTheThirdRepetition(): void
    {
        $this->request('/nplus1');

        $withCaller = array_values(array_filter($this->onlyTrace()['spans'], static fn (array $s): bool => isset($s['attributes']['code.line.number'])));
        self::assertNotEmpty($withCaller);
        $comment = array_values(array_filter($withCaller, static fn (array $s): bool => str_contains($s['attributes']['db.query.text'], 'FROM comment')));
        self::assertCount(1, $comment);
        self::assertStringEndsWith('TestController::nPlusOne', $comment[0]['attributes']['code.function.name']);
        self::assertStringEndsWith('TestController.php', $comment[0]['attributes']['code.file.path']);
    }

    public function testCommandsLetAnAgentFindTheNPlusOneInTwoSteps(): void
    {
        $this->request('/nplus1');

        $commands = new Commands($this->store());
        $list = json_decode($commands->traces(['limit' => '5']), true, flags: \JSON_THROW_ON_ERROR);
        $detail = json_decode($commands->trace($list['traces'][0]['traceId'], []), true, flags: \JSON_THROW_ON_ERROR);

        $finding = $detail['findings'][0];
        self::assertSame('n_plus_one', $finding['type']);
        self::assertSame(8, $finding['repetitions']);
        self::assertSame('SELECT * FROM comment WHERE article_id = ?', $finding['query']);
        self::assertStringEndsWith('TestController::nPlusOne', $finding['controller']);
        self::assertStringEndsWith('TestController::nPlusOne', $finding['caller']['code.function.name']);
        // the compact tree collapses the repeated statement
        $repeated = array_values(array_filter($detail['tree']['children'], static fn (array $n): bool => isset($n['repetitions'])));
        self::assertSame(8, $repeated[\count($repeated) - 1]['repetitions']);
    }

    public function testExceptionTraceIsAnErrorWithStacktrace(): void
    {
        $this->request('/boom');

        $trace = $this->onlyTrace();
        self::assertSame('error', $trace['status']);
        self::assertSame(500, $trace['spans'][0]['attributes']['http.response.status_code']);
        self::assertSame(\LogicException::class, $trace['spans'][0]['attributes']['exception.type']);
        self::assertStringContainsString('TestController', $trace['spans'][0]['attributes']['exception.stacktrace']);
    }

    public function testFailingStoreDoesNotBreakTheResponse(): void
    {
        $this->kernel->shutdown();
        @mkdir($this->dir, 0o775, true);
        file_put_contents($this->dir.'/blocked', 'x');
        $this->kernel = new TestKernel($this->dir, 'file://'.$this->dir.'/blocked/recorder');
        $this->kernel->boot();

        $request = Request::create('/nplus1');
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('comments: 0', $response->getContent());
    }

    public function testInlineSqlValuesAndDriverMessagesAreNotRecorded(): void
    {
        $this->request('/inline');

        $trace = $this->onlyTrace();
        $json = json_encode($trace, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret-value', $json);
        self::assertStringContainsString('SELECT ? WHERE ? = ? AND ? = ?', $json);
        $failed = array_values(array_filter($trace['spans'], static fn (array $s): bool => 'error' === $s['status']));
        self::assertCount(1, $failed);
        self::assertSame('Doctrine\DBAL\Driver\PDO\Exception', $failed[0]['attributes']['exception.type']);
        self::assertArrayNotHasKey('exception.message', $failed[0]['attributes']);
        self::assertArrayNotHasKey('exception.stacktrace', $failed[0]['attributes']);
    }

    public function testStacktraceHoldsNoArguments(): void
    {
        $this->request('/secret-args');

        $trace = $this->onlyTrace();
        self::assertStringNotContainsString('hunter2', json_encode($trace, \JSON_THROW_ON_ERROR));
        self::assertStringContainsString('login()', $trace['spans'][0]['attributes']['exception.stacktrace']);
    }

    public function testNotFoundIsNotAnErrorTrace(): void
    {
        $this->request('/does-not-exist');

        $trace = $this->onlyTrace();
        self::assertSame('ok', $trace['status']);
        self::assertSame(404, $trace['spans'][0]['attributes']['http.response.status_code']);
        self::assertSame('GET', $trace['spans'][0]['name']);
    }

    public function testDisabledRecorderRecordsNothingAndWrapsNothing(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new TestKernel($this->dir, null, false);
        $this->kernel->boot();

        $this->request('/nplus1');

        self::assertCount(0, $this->store()->find(new Criteria()));
        // Disabled means absent: no statement is wrapped, so the cost is the same as without the bundle.
        $doctrine = $this->kernel->getContainer()->get('doctrine');
        self::assertInstanceOf(\Doctrine\Persistence\ConnectionRegistry::class, $doctrine);
        $connection = $doctrine->getConnection();
        self::assertInstanceOf(\Doctrine\DBAL\Connection::class, $connection);
        foreach ($connection->getConfiguration()->getMiddlewares() as $middleware) {
            self::assertNotInstanceOf(\Recorder\Bundle\Doctrine\RecorderMiddleware::class, $middleware);
        }
        self::assertNotInstanceOf(\Recorder\Bundle\HttpClient\RecorderHttpClient::class, $this->kernel->getContainer()->get('test.http_client'));
    }

    public function testHttpClientServiceIsDecorated(): void
    {
        self::assertInstanceOf(\Recorder\Bundle\HttpClient\RecorderHttpClient::class, $this->kernel->getContainer()->get('test.http_client'));
    }

    public function testUnsupportedDsnDoesNotBreakTheResponse(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new TestKernel($this->dir, 'redis://nope');
        $this->kernel->boot();

        $request = Request::create('/nplus1');
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyTrace(): array
    {
        $summaries = $this->store()->find(new Criteria());
        self::assertCount(1, $summaries);
        $trace = $this->store()->read($summaries[0]['traceId']);
        self::assertNotNull($trace);

        return $trace;
    }

    private function store(): StoreInterface
    {
        $locator = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $locator);
        $store = $locator->get('recorder.store');
        self::assertInstanceOf(StoreInterface::class, $store);

        return $store;
    }

    private function request(string $path): void
    {
        $request = Request::create($path);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
    }
}
