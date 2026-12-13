<?php

declare(strict_types=1);

namespace Recorder\Bundle\Tests;

use PHPUnit\Framework\TestCase;
use Recorder\Bundle\HttpClient\RecorderHttpClient;
use Recorder\Finding\FindingsDetector;
use Recorder\Level;
use Recorder\Recorder;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpClientTest extends TestCase
{
    public function testOneClientSpanPerCallWithMethodHostAndStatus(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET');
        $client = new RecorderHttpClient(new MockHttpClient(new MockResponse('ok', ['http_code' => 200])), $recorder);

        $client->request('GET', 'https://api.example.com/users/42?token=secret')->getContent();
        $data = $recorder->finish()?->toArray();

        self::assertNotNull($data);
        self::assertCount(2, $data['spans']);
        $span = $data['spans'][1];
        self::assertSame('client', $span['kind']);
        self::assertSame('api.example.com', $span['attributes']['server.address']);
        self::assertSame(200, $span['attributes']['http.response.status_code']);
        self::assertSame($data['spans'][0]['spanId'], $span['parentId']);
        self::assertStringNotContainsString('secret', json_encode($data, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('users/42', json_encode($data, \JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('url.full', $span['attributes']);
    }

    public function testFullLevelKeepsTheFullUrl(): void
    {
        $recorder = new Recorder(Level::Full);
        $recorder->startTrace('http', 'GET');
        $client = new RecorderHttpClient(new MockHttpClient(new MockResponse('ok')), $recorder);
        $client->request('GET', 'https://api.example.com/users/42')->getContent();

        self::assertSame('https://api.example.com/users/42', $recorder->finish()?->toArray()['spans'][1]['attributes']['url.full'] ?? null);
    }

    public function testUpstream500IsAnErrorSpanWithTheStatusCode(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET');
        $client = new RecorderHttpClient(new MockHttpClient(new MockResponse('boom', ['http_code' => 500])), $recorder);

        $client->request('GET', 'https://api.example.com/')->getStatusCode();
        $span = $recorder->finish()?->toArray()['spans'][1] ?? [];

        self::assertSame('error', $span['status']);
        self::assertSame(500, $span['attributes']['http.response.status_code']);
    }

    public function testTransportErrorEndsTheSpanAndLeavesNoOpenSpan(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET');
        $client = new RecorderHttpClient(new MockHttpClient(static fn () => new MockResponse('', ['error' => 'timeout'])), $recorder);

        try {
            $client->request('GET', 'https://api.example.com/')->getStatusCode();
            self::fail('Expected a transport exception.');
        } catch (TransportException) {
        }
        $data = $recorder->finish()?->toArray();

        self::assertNotNull($data);
        self::assertSame('error', $data['spans'][1]['status']);
        self::assertArrayNotHasKey('recorder.unclosed', $data['spans'][1]['attributes'], 'the span was ended by the client, not by the flush');
        self::assertArrayNotHasKey('exception.message', $data['spans'][1]['attributes']);
    }

    public function testConcurrentCallsAreSiblingsNotNested(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET');
        $client = new RecorderHttpClient(new MockHttpClient(static fn () => new MockResponse('ok')), $recorder);

        $a = $client->request('GET', 'https://a.example.com/');
        $b = $client->request('GET', 'https://b.example.com/');
        $recorder->startSpan('SELECT')->end();
        foreach ($client->stream([$a, $b]) as $chunk) {
            unset($chunk);
        }
        $data = $recorder->finish()?->toArray();

        self::assertNotNull($data);
        $rootId = $data['spans'][0]['spanId'];
        foreach ($data['spans'] as $i => $span) {
            if ($i > 0) {
                self::assertSame($rootId, $span['parentId'], $span['name'].' hangs under the root');
                self::assertArrayNotHasKey('recorder.unclosed', $span['attributes']);
            }
        }
        self::assertCount(4, $data['spans']);
    }

    public function testDuplicateCallsBecomeAFinding(): void
    {
        $recorder = new Recorder();
        $recorder->startTrace('http', 'GET');
        $client = new RecorderHttpClient(new MockHttpClient(static fn () => new MockResponse('ok')), $recorder);
        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', 'https://api.example.com/config?x='.$i)->getContent();
        }
        $client->request('GET', 'https://api.example.com/other')->getContent();
        $data = $recorder->finish()?->toArray();
        self::assertNotNull($data);

        $findings = (new FindingsDetector())->detect($data);
        $duplicates = array_values(array_filter($findings, static fn (array $f): bool => 'duplicate_http' === $f['type']));
        self::assertCount(1, $duplicates);
        self::assertSame(3, $duplicates[0]['repetitions']);
    }

    public function testNothingIsRecordedOutsideATrace(): void
    {
        $recorder = new Recorder();
        $client = new RecorderHttpClient(new MockHttpClient(new MockResponse('ok')), $recorder);

        self::assertSame('ok', $client->request('GET', 'https://api.example.com/')->getContent());
        self::assertNull($recorder->finish());
    }
}
