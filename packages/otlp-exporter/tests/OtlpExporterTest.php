<?php

declare(strict_types=1);

namespace Recorder\Bridge\Otlp\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Bridge\Otlp\OtlpExporter;
use Recorder\Bridge\Otlp\OtlpExporterFactory;
use Recorder\Export\ExporterFactory;
use Recorder\Recorder;
use Recorder\SpanKind;
use Recorder\Store\Gate;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OtlpExporterTest extends TestCase
{
    private const ENDPOINT = 'http://collector.test:4318/v1/traces';

    protected function setUp(): void
    {
        Gate::reset('otlp-breaker:'.self::ENDPOINT);
    }

    protected function tearDown(): void
    {
        Gate::reset('otlp-breaker:'.self::ENDPOINT);
    }

    public function testTraceIsMappedToOtlpJson(): void
    {
        $sent = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = ['method' => $method, 'url' => $url, 'body' => json_decode($options['body'], true)];

            return new MockResponse('{}');
        });

        $trace = $this->trace();
        (new OtlpExporter($client, self::ENDPOINT))->export([$trace]);

        self::assertIsArray($sent);
        self::assertSame('POST', $sent['method']);
        self::assertSame(self::ENDPOINT, $sent['url']);
        $resourceSpans = $sent['body']['resourceSpans'][0];
        self::assertContains(['key' => 'service.name', 'value' => ['stringValue' => 'shop']], $resourceSpans['resource']['attributes']);
        $spans = $resourceSpans['scopeSpans'][0]['spans'];
        self::assertCount(3, $spans);

        [$root, $query, $failed] = $spans;
        self::assertSame($trace['traceId'], $root['traceId']);
        self::assertSame(32, \strlen($root['traceId']));
        self::assertSame(16, \strlen($root['spanId']));
        self::assertSame('', $root['parentSpanId']);
        self::assertSame(2, $root['kind'], 'server');
        self::assertSame((string) $trace['spans'][0]['start'], $root['startTimeUnixNano']);
        self::assertSame((string) ($trace['spans'][0]['start'] + $trace['spans'][0]['duration']), $root['endTimeUnixNano']);
        self::assertContains(['key' => 'http.response.status_code', 'value' => ['intValue' => '200']], $root['attributes']);
        self::assertContains(['key' => 'recorder.cached', 'value' => ['boolValue' => false]], $root['attributes']);
        self::assertContains(['key' => 'recorder.ratio', 'value' => ['doubleValue' => 0.5]], $root['attributes']);
        self::assertNotContains('recorder.nothing', array_column($root['attributes'], 'key'), 'null values are left out');

        self::assertSame($root['spanId'], $query['parentSpanId']);
        self::assertSame(3, $query['kind'], 'client');
        self::assertSame(['code' => 0], $query['status'], 'unset, as OpenTelemetry asks for spans without an error');
        self::assertSame(['code' => 2, 'message' => 'timeout'], $failed['status']);
    }

    public function testTheLinkOfAWorkerTraceBecomesAnOtlpSpanLink(): void
    {
        $trace = $this->trace();
        $trace['spans'][0]['attributes'] += ['recorder.link.trace_id' => '0af7651916cd43dd8448eb211c80319c', 'recorder.link.span_id' => 'b7ad6b7169203331'];

        $spans = (new OtlpExporter(new MockHttpClient(), self::ENDPOINT))->payload([$trace])['resourceSpans'][0]['scopeSpans'][0]['spans'];

        self::assertSame([['traceId' => '0af7651916cd43dd8448eb211c80319c', 'spanId' => 'b7ad6b7169203331']], $spans[0]['links']);
        self::assertNotContains('recorder.link.trace_id', array_column($spans[0]['attributes'], 'key'));
        self::assertArrayNotHasKey('links', $spans[1]);
    }

    public function testFailureTripsTheBreakerForAllProcesses(): void
    {
        $calls = 0;
        $client = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse('', ['http_code' => 503]);
        });
        $exporter = new OtlpExporter($client, self::ENDPOINT);

        try {
            $exporter->export([$this->trace()]);
            self::fail('A failed export must throw.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('503', $e->getMessage());
        }
        $exporter->export([$this->trace()]);
        (new OtlpExporter($client, self::ENDPOINT))->export([$this->trace()]);

        self::assertSame(1, $calls, 'the next exports are skipped while the breaker is tripped');
    }

    public function testNothingIsSentWithoutTraces(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('no request expected'));
        (new OtlpExporter($client, self::ENDPOINT))->export([]);
        $this->addToAssertionCount(1);
    }

    public function testDsn(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse('{}');
        });
        foreach (['otlp://127.0.0.1:4318', 'otlps://tempo.example/otlp/v1/traces?timeout=1'] as $dsn) {
            (new ExporterFactory([new OtlpExporterFactory($client)]))->createExporter($dsn)->export([$this->trace()]);
        }

        self::assertSame(['http://127.0.0.1:4318/v1/traces', 'https://tempo.example/otlp/v1/traces'], $urls);
        foreach (['http://127.0.0.1:4318/v1/traces', 'https://tempo.example/otlp/v1/traces'] as $endpoint) {
            Gate::reset('otlp-breaker:'.$endpoint);
        }

        $this->expectException(\InvalidArgumentException::class);
        (new ExporterFactory([new OtlpExporterFactory($client)]))->createExporter('sentry://secret@host/1');
    }

    /**
     * @return array<string, mixed>
     */
    private function trace(): array
    {
        $recorder = new Recorder(resource: ['service.name' => 'shop']);
        $root = $recorder->startTrace('http', 'GET home', ['http.response.status_code' => 200, 'recorder.cached' => false, 'recorder.ratio' => 0.5, 'recorder.nothing' => null]);
        $recorder->startSpan('SELECT', SpanKind::Client, ['db.query.text' => 'SELECT 1'])->end();
        $recorder->startSpan('GET api.test', SpanKind::Client)->setError('timeout')->end();
        $root->end();
        $trace = $recorder->finish();
        self::assertNotNull($trace);

        return $trace->toArray();
    }
}
