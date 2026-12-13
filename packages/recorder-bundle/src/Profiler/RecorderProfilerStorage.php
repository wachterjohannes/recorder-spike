<?php

declare(strict_types=1);

namespace Recorder\Bundle\Profiler;

use Recorder\Level;
use Recorder\RecorderInterface;
use Recorder\Store\Criteria;
use Recorder\Store\StoreInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\HttpKernel\Profiler\ProfilerStorageInterface;

/**
 * Stage A: the profiler writes into the running trace and reads from the Recorder store.
 *
 * - write(): every collector becomes one snapshot "collector.<name>", except those that spans already cover.
 * - read(): the Profile is rebuilt from the snapshots. Panels and templates stay untouched.
 * - Collector snapshots are only stored at Level::Full. The toolbar and the panels need Full, as in dev.
 * - Sub-requests (child profiles) are not modelled. The profile of an error page rendered as a sub-request is lost.
 * - Snapshots are PHP serialized. The store must be as trusted as the application: write access to it means object injection.
 */
final class RecorderProfilerStorage implements ProfilerStorageInterface
{
    /**
     * @param \Closure(): StoreInterface $store
     * @param list<string>               $coveredByDoctrineSpans collector names rebuilt from spans instead of a snapshot
     */
    public function __construct(
        private readonly RecorderInterface $recorder,
        private readonly \Closure $store,
        private readonly ?DataCollectorInterface $doctrineCollector = null,
        private readonly ?SpanDebugDataHolder $holder = null,
        private readonly array $coveredByDoctrineSpans = ['db'],
    ) {
    }

    public function write(Profile $profile): bool
    {
        if (!$this->recorder->isRecording() || null !== $profile->getParentToken()) {
            return false;
        }
        $full = Level::Full === $this->recorder->level();
        // Below Full only the token and the status are kept: url, ip and collector dumps carry query strings, bodies and cookies.
        $this->recorder->addSnapshot('profile', [
            'token' => $profile->getToken(),
            'ip' => $full ? $profile->getIp() : '',
            'method' => $profile->getMethod(),
            'url' => $full ? $profile->getUrl() : preg_replace('/[?#].*$/', '', (string) $profile->getUrl()),
            'time' => $profile->getTime(),
            'status_code' => $profile->getStatusCode(),
            'virtual_type' => $profile->getVirtualType(),
        ]);
        $this->recorder->spans()[0]->setAttribute('symfony.profiler.token', $profile->getToken());
        foreach ($full ? $profile->getCollectors() : [] as $name => $collector) {
            if (null !== $this->holder && \in_array($name, $this->coveredByDoctrineSpans, true)) {
                continue;
            }
            $this->recorder->addSnapshot('collector.'.$name, [
                'class' => $collector::class,
                'serialized' => base64_encode(serialize($collector)),
            ]);
        }

        return true;
    }

    public function read(string $token): ?Profile
    {
        $summaries = ($this->store)()->find(new Criteria(limit: 1, profileToken: $token));
        if ([] === $summaries) {
            return null;
        }
        $trace = ($this->store)()->read($summaries[0]['traceId']);
        if (null === $trace) {
            return null;
        }
        $meta = $summaries[0]['profile'];
        $profile = new Profile($token);
        $profile->setIp($meta['ip'] ?? '');
        $profile->setMethod($meta['method'] ?? '');
        $profile->setUrl($meta['url'] ?? '');
        $profile->setTime($meta['time'] ?? 0);
        $profile->setStatusCode($meta['status_code'] ?? 0);
        $profile->setVirtualType($meta['virtual_type'] ?? null);

        $collectors = [];
        foreach ($trace['snapshots'] as $snapshot) {
            if (!str_starts_with($snapshot['type'], 'collector.')) {
                continue;
            }
            // Only this bridge wrote these snapshots. The reader of the agent commands never unserializes them.
            $collector = unserialize(base64_decode($snapshot['data']['serialized'], true) ?: '', ['allowed_classes' => true]);
            if ($collector instanceof DataCollectorInterface) {
                $collectors[$collector->getName()] = $collector;
            }
        }
        if (null !== $this->doctrineCollector && null !== $this->holder) {
            $collector = clone $this->doctrineCollector;
            $this->holder->useStoredSpans($trace['spans']);
            try {
                $collector->collect(new Request(), new Response());
                if ($collector instanceof LateDataCollectorInterface) {
                    $collector->lateCollect();
                }
            } finally {
                $this->holder->useStoredSpans(null);
            }
            $collectors[$collector->getName()] = $collector;
        }
        $profile->setCollectors($collectors);

        return $profile;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function find(?string $ip, ?string $url, ?int $limit, ?string $method, ?int $start = null, ?int $end = null, ?string $statusCode = null, ?\Closure $filter = null): array
    {
        $tokens = [];
        foreach (($this->store)()->find(new Criteria(limit: 1000)) as $summary) {
            $p = $summary['profile'] ?? null;
            if (null === $p) {
                continue;
            }
            if (null !== $ip && !str_contains((string) $p['ip'], $ip)) {
                continue;
            }
            if (null !== $url && !str_contains((string) $p['url'], $url)) {
                continue;
            }
            if (null !== $method && $p['method'] !== $method) {
                continue;
            }
            if (null !== $statusCode && (string) $p['status_code'] !== $statusCode) {
                continue;
            }
            if (null !== $start && $p['time'] < $start) {
                continue;
            }
            if (null !== $end && $p['time'] > $end) {
                continue;
            }
            $row = [
                'token' => $p['token'],
                'ip' => $p['ip'],
                'method' => $p['method'],
                'url' => $p['url'],
                'time' => $p['time'],
                'parent' => null,
                'status_code' => $p['status_code'],
                'virtual_type' => $p['virtual_type'] ?? 'request',
            ];
            if (null !== $filter && !$filter($row)) {
                continue;
            }
            $tokens[] = $row;
            if (null !== $limit && \count($tokens) >= $limit) {
                break;
            }
        }

        return $tokens;
    }

    public function purge(): void
    {
        ($this->store)()->purge();
    }
}
