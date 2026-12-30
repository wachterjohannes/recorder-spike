<?php

declare(strict_types=1);

namespace Recorder\Export;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ExporterFactory
{
    /**
     * otlp://host[:port][/path]?timeout=0.25&breaker=5   plain HTTP, the usual case for a collector on the same host
     * otlps://host[:port][/path]                         HTTPS
     * Without a path the standard one is used: /v1/traces.
     */
    public static function fromDsn(#[\SensitiveParameter] string $dsn, HttpClientInterface $client): ExporterInterface
    {
        $parts = parse_url($dsn);
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || !\in_array($parts['scheme'], ['otlp', 'otlps'], true)) {
            throw new \InvalidArgumentException(\sprintf('Unsupported exporter DSN "%s".', preg_replace('#://.*#', '://…', $dsn)));
        }
        parse_str($parts['query'] ?? '', $query);
        $path = $parts['path'] ?? '';
        $endpoint = ('otlps' === $parts['scheme'] ? 'https' : 'http').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').('' === trim($path, '/') ? '/v1/traces' : $path);

        return new OtlpExporter(
            $client,
            $endpoint,
            is_numeric($query['timeout'] ?? null) ? (float) $query['timeout'] : 0.25,
            is_numeric($query['breaker'] ?? null) ? (int) $query['breaker'] : 5,
        );
    }
}
