<?php

declare(strict_types=1);

namespace Recorder\Bundle\HttpClient;

use Recorder\Level;
use Recorder\RecorderInterface;
use Recorder\SpanInterface;
use Recorder\SpanKind;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * One client span per outgoing call. It ends with the last chunk, on an error, or when the response is dropped.
 * At minimal only method and host are recorded. The path can carry ids and tokens.
 */
final class RecorderHttpClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    public function __construct(HttpClientInterface $client, private readonly RecorderInterface $recorder)
    {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (!$this->recorder->isRecording()) {
            return $this->client->request($method, $url, $options);
        }

        $parts = parse_url($url);
        $host = \is_array($parts) ? ($parts['host'] ?? '') : '';
        $attributes = [
            'http.request.method' => $method,
            'server.address' => $host,
            'url.scheme' => \is_array($parts) ? ($parts['scheme'] ?? '') : '',
            'recorder.http.fingerprint' => hash('xxh3', $method.' '.strtok($url, '?')),
        ];
        if (\is_array($parts) && isset($parts['port'])) {
            $attributes['server.port'] = $parts['port'];
        }
        if (Level::Full === $this->recorder->level()) {
            $attributes['url.full'] = $url;
        }
        $span = $this->recorder->startDetachedSpan($method.' '.$host, SpanKind::Client, $attributes);

        $passthru = static function (ChunkInterface $chunk, AsyncContext $context) use ($span): \Generator {
            try {
                if ($chunk->isTimeout()) {
                    yield $chunk;

                    return;
                }
                if ($chunk->isFirst()) {
                    $status = $context->getStatusCode();
                    $span->setAttribute('http.response.status_code', $status);
                    if ($status >= 500) {
                        $span->setError();
                    }
                }
                if ($chunk->isLast()) {
                    $span->end();
                }
            } catch (TransportExceptionInterface $e) {
                self::fail($span, $e);
                throw $e;
            }

            yield $chunk;
        };

        try {
            return new AsyncResponse($this->client, $method, $url, $options, $passthru);
        } catch (\Throwable $e) {
            self::fail($span, $e);
            throw $e;
        }
    }

    private static function fail(SpanInterface $span, \Throwable $e): void
    {
        $span->recordException($e, withMessage: false, withTrace: false);
        $span->end();
    }
}
