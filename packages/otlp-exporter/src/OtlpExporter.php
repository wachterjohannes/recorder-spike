<?php

declare(strict_types=1);

namespace Recorder\Bridge\Otlp;

use Recorder\Export\ExporterInterface;
use Recorder\Store\Gate;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OTLP over HTTP with the JSON encoding. Works with Tempo, the OpenTelemetry Collector and Grafana Alloy.
 * Span names, kinds and attribute names are already the OpenTelemetry ones, so this is a plain mapping.
 * Snapshots are not exported: OTLP has no place for them.
 */
final class OtlpExporter implements ExporterInterface
{
    private const KIND = ['internal' => 1, 'server' => 2, 'client' => 3, 'producer' => 4, 'consumer' => 5];
    private const STATUS_UNSET = 0;
    private const STATUS_ERROR = 2;

    /**
     * @param HttpClientInterface $client         must not be the client that Recorder decorates
     * @param int                 $breakerSeconds after a failed export all processes skip exports for this long (see Gate)
     */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly string $endpoint,
        private readonly float $timeout = 0.25,
        private readonly int $breakerSeconds = 5,
    ) {
    }

    public function export(array $traces): void
    {
        if ([] === $traces || Gate::isTripped($this->gate(), $this->breakerSeconds)) {
            return;
        }
        try {
            $status = $this->client->request('POST', $this->endpoint, [
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout * 4,
                'json' => $this->payload($traces),
            ])->getStatusCode();
        } catch (\Throwable $e) {
            Gate::trip($this->gate());

            throw $e;
        }
        if ($status >= 300) {
            Gate::trip($this->gate());

            throw new \RuntimeException(\sprintf('The OTLP endpoint answered with status %d.', $status));
        }
    }

    /**
     * @param list<array<string, mixed>> $traces
     *
     * @return array<string, mixed>
     */
    public function payload(array $traces): array
    {
        $resourceSpans = [];
        foreach ($traces as $trace) {
            $spans = [];
            foreach ($trace['spans'] as $span) {
                $status = ['code' => 'error' === $span['status'] ? self::STATUS_ERROR : self::STATUS_UNSET];
                if (isset($span['statusMessage'])) {
                    $status['message'] = (string) $span['statusMessage'];
                }
                $attributes = $span['attributes'];
                // A worker trace points back at the span that dispatched its message. OTLP has a field for that.
                $links = [];
                if (isset($attributes['recorder.link.trace_id'], $attributes['recorder.link.span_id'])) {
                    $links[] = ['traceId' => (string) $attributes['recorder.link.trace_id'], 'spanId' => (string) $attributes['recorder.link.span_id']];
                    unset($attributes['recorder.link.trace_id'], $attributes['recorder.link.span_id']);
                }
                $spans[] = [
                    'traceId' => $trace['traceId'],
                    'spanId' => $span['spanId'],
                    'parentSpanId' => $span['parentId'] ?? '',
                    'name' => $span['name'],
                    'kind' => self::KIND[$span['kind']] ?? 0,
                    // 64 bit integers are strings in the JSON encoding of protobuf.
                    'startTimeUnixNano' => (string) $span['start'],
                    'endTimeUnixNano' => (string) ($span['start'] + $span['duration']),
                    'attributes' => self::attributes($attributes),
                    'status' => $status,
                ] + ([] === $links ? [] : ['links' => $links]);
            }
            $resourceSpans[] = [
                'resource' => ['attributes' => self::attributes($trace['resource'] ?? [])],
                'scopeSpans' => [['scope' => ['name' => 'recorder'], 'spans' => $spans]],
            ];
        }

        return ['resourceSpans' => $resourceSpans];
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return list<array{key: string, value: array<string, mixed>}>
     */
    private static function attributes(array $attributes): array
    {
        $out = [];
        foreach ($attributes as $key => $value) {
            if (null === $value) {
                continue;
            }
            $out[] = ['key' => (string) $key, 'value' => match (true) {
                \is_bool($value) => ['boolValue' => $value],
                \is_int($value) => ['intValue' => (string) $value],
                \is_float($value) => ['doubleValue' => $value],
                default => ['stringValue' => \is_scalar($value) ? (string) $value : '['.get_debug_type($value).']'],
            }];
        }

        return $out;
    }

    private function gate(): string
    {
        return 'otlp-breaker:'.$this->endpoint;
    }
}
