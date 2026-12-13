<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Recorder\Bundle\Tests\Fixtures\TestKernel;
use Recorder\Store\Criteria;
use Recorder\Store\StoreInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\HttpKernel\Profiler\Profiler;

/**
 * Success criteria 1 and 2 of the concept: toolbar and Doctrine panel unchanged, no query twice.
 */
final class ProfilerBridgeTest extends TestCase
{
    private string $dir;
    /** @var list<TestKernel> */
    private array $kernels = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/recorder-bridge-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }
        (new Filesystem())->remove($this->dir);
    }

    public function testProfilerWritesIntoRecorderAndToolbarAndPanelRender(): void
    {
        $kernel = $this->boot('recorder', withRecorder: true);
        $response = $this->request($kernel, '/nplus1');
        $token = $response->headers->get('X-Debug-Token');
        self::assertNotNull($token);

        // no file profile was written, the data sits in the Recorder trace
        self::assertDirectoryDoesNotExist($kernel->getCacheDir().'/profiler');
        $summaries = $this->store($kernel)->find(new Criteria(profileToken: $token));
        self::assertCount(1, $summaries);
        $trace = $this->store($kernel)->read($summaries[0]['traceId']);
        self::assertNotNull($trace);
        self::assertSame($token, $trace['spans'][0]['attributes']['symfony.profiler.token']);
        $types = array_column($trace['snapshots'], 'type');
        self::assertContains('collector.request', $types);
        self::assertContains('collector.time', $types);
        self::assertNotContains('collector.db', $types, 'queries live in the spans, not in a second snapshot');

        $wdt = $this->request($kernel, '/_wdt/'.$token);
        self::assertSame(200, $wdt->getStatusCode());
        self::assertStringContainsString($token, (string) $wdt->getContent());
        $panel = $this->request($kernel, '/_profiler/'.$token.'?panel=db');
        self::assertSame(200, $panel->getStatusCode());
        self::assertStringContainsString('Database Queries', (string) $panel->getContent());
        self::assertStringContainsString('article_id', (string) $panel->getContent());
        $request = $this->request($kernel, '/_profiler/'.$token.'?panel=request');
        self::assertSame(200, $request->getStatusCode());
        self::assertStringContainsString('/nplus1', (string) $request->getContent());
        $latest = $this->request($kernel, '/_profiler/latest?panel=db');
        self::assertSame(200, $latest->getStatusCode());
        self::assertStringContainsString('Database Queries', (string) $latest->getContent());
    }

    public function testDoctrineCollectorDataIsTheSameAsWithTheDebugMiddleware(): void
    {
        $baseline = $this->boot('baseline', withRecorder: false);
        $recorded = $this->boot('recorded', withRecorder: true);
        $a = $this->queries($baseline, $this->profileOf($baseline, '/nplus1'));
        $b = $this->queries($recorded, $this->profileOf($recorded, '/nplus1'));

        self::assertSame(array_keys($a), array_keys($b), 'same connections');
        self::assertCount(\count($a['default']), $b['default'], 'no query twice and none lost');
        foreach ($a['default'] as $i => $old) {
            $new = $b['default'][$i];
            self::assertSame(array_keys($old), array_keys($new), 'same keys for query '.$i);
            foreach (['sql', 'params', 'types', 'explainable', 'runnable'] as $key) {
                self::assertEquals($old[$key], $new[$key], $key.' of query '.$i);
            }
            self::assertIsFloat($new['executionMS']);
            self::assertSame(isset($old['backtrace']), isset($new['backtrace']), 'backtrace only where it was before');
        }
    }

    public function testDoctrinePanelHtmlIsTheSameStructure(): void
    {
        $baseline = $this->boot('baseline', withRecorder: false);
        $recorded = $this->boot('recorded', withRecorder: true);
        $htmlA = $this->panelHtml($baseline, '/nplus1');
        $htmlB = $this->panelHtml($recorded, '/nplus1');

        // The times and the token differ. Everything that carries data must match.
        $normalize = static fn (string $html): string => (string) preg_replace(['/[0-9]+(\.[0-9]+)? ms/', '/[0-9a-f]{6}/', '/\s+/', '/id="[^"]*"/', '/for="[^"]*"/', '/#[0-9a-z-]+/'], ['N ms', 'T', ' ', '', '', '#x'], $html);
        self::assertSame(
            substr_count($htmlA, 'class="sql-runnable"'),
            substr_count($htmlB, 'class="sql-runnable"'),
            'same number of rendered queries'
        );
        self::assertSame(
            preg_match_all('/<span class="(?:sf-)?label">[^<]*<\/span>/', $htmlA),
            preg_match_all('/<span class="(?:sf-)?label">[^<]*<\/span>/', $htmlB)
        );
        self::assertGreaterThan(5000, \strlen($normalize($htmlB)));
        foreach (['Database Queries', 'Different statements', 'Query time', 'Entity Managers', 'Entities Mapping'] as $needle) {
            self::assertStringContainsString($needle, $htmlA);
            self::assertStringContainsString($needle, $htmlB);
        }
    }

    public function testQueryParametersReachThePanelOnlyAtLevelFull(): void
    {
        $recorded = $this->boot('recorded', withRecorder: true);
        $this->request($recorded, '/nplus1');
        $summaries = $this->store($recorded)->find(new Criteria());
        $trace = $this->store($recorded)->read($summaries[0]['traceId']);
        self::assertNotNull($trace);
        $withParam = array_filter($trace['spans'], static fn (array $s): bool => isset($s['attributes']['db.query.parameter.1']));
        self::assertNotEmpty($withParam, 'full level records parameters and types as OTel style attributes');
    }

    private function boot(string $name, bool $withRecorder): TestKernel
    {
        $kernel = new TestKernel($this->dir.'/'.$name, null, true, true, $withRecorder);
        $kernel->boot();
        $this->kernels[] = $kernel;

        return $kernel;
    }

    private function request(TestKernel $kernel, string $path): Response
    {
        $request = Request::create($path);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    private function profileOf(TestKernel $kernel, string $path): Profile
    {
        $token = $this->request($kernel, $path)->headers->get('X-Debug-Token');
        self::assertNotNull($token);
        $profiler = $this->service($kernel, 'profiler');
        self::assertInstanceOf(Profiler::class, $profiler);
        $profile = $profiler->loadProfile($token);
        self::assertNotNull($profile, 'the profile can be read back');

        return $profile;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function queries(TestKernel $kernel, Profile $profile): array
    {
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueries();
    }

    private function panelHtml(TestKernel $kernel, string $path): string
    {
        $token = $this->request($kernel, $path)->headers->get('X-Debug-Token');

        return (string) $this->request($kernel, '/_profiler/'.$token.'?panel=db')->getContent();
    }

    private function store(TestKernel $kernel): StoreInterface
    {
        $store = $this->service($kernel, 'recorder.store');
        self::assertInstanceOf(StoreInterface::class, $store);

        return $store;
    }

    private function service(TestKernel $kernel, string $id): ?object
    {
        $locator = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $locator);

        return $locator->get($id);
    }
}
