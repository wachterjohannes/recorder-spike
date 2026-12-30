<?php

declare(strict_types=1);

namespace Recorder\Bridge\Otlp;

use Recorder\Export\ExporterFactoryInterface;
use Recorder\Export\ExporterInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * otlp://host[:port][/path]?timeout=0.25&breaker=5   plain HTTP, the usual case for a collector on the same host
 * otlps://host[:port][/path]                         HTTPS
 * Without a path the standard one is used: /v1/traces.
 */
final class OtlpExporterFactory implements ExporterFactoryInterface
{
    private readonly HttpClientInterface $client;

    /**
     * @param HttpClientInterface|null $client must not be the client that Recorder decorates: every export would be recorded
     */
    public function __construct(?HttpClientInterface $client = null)
    {
        $this->client = $client ?? HttpClient::create();
    }

    public function supports(#[\SensitiveParameter] string $dsn): bool
    {
        return str_starts_with($dsn, 'otlp://') || str_starts_with($dsn, 'otlps://');
    }

    public function createExporter(#[\SensitiveParameter] string $dsn): ExporterInterface
    {
        $parts = parse_url($dsn);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('Invalid OTLP DSN.');
        }
        parse_str($parts['query'] ?? '', $query);
        $path = $parts['path'] ?? '';
        $endpoint = ('otlps' === $parts['scheme'] ? 'https' : 'http').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').('' === trim($path, '/') ? '/v1/traces' : $path);

        return new OtlpExporter(
            $this->client,
            $endpoint,
            is_numeric($query['timeout'] ?? null) ? (float) $query['timeout'] : 0.25,
            is_numeric($query['breaker'] ?? null) ? (int) $query['breaker'] : 5,
        );
    }
}
