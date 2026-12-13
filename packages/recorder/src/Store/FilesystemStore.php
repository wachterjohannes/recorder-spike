<?php

declare(strict_types=1);

namespace Recorder\Store;

use Recorder\Summary;
use Recorder\Trace;

/**
 * One NDJSON line per trace, one file per day. No index.
 */
final class FilesystemStore implements StoreInterface
{
    /**
     * @param int $retentionDays day files older than this are deleted when a new day file is created
     */
    public function __construct(private readonly string $directory, private readonly int $retentionDays = 7)
    {
    }

    public function write(Trace $trace): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('Cannot create directory "%s".', $this->directory));
        }
        $line = json_encode($trace->toArray(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (false === $line) {
            throw new \RuntimeException('Cannot encode trace: '.json_last_error_msg());
        }
        $file = $this->directory.'/traces-'.gmdate('Ymd', intdiv($trace->startUnixNano, 1_000_000_000)).'.ndjson';
        $isNewFile = !is_file($file);
        // The leading newline keeps a line that an earlier crashed write left unfinished from swallowing this one. The reader skips empty lines.
        if (false === @file_put_contents($file, "\n".$line, \FILE_APPEND | \LOCK_EX)) {
            throw new \RuntimeException(\sprintf('Cannot write "%s".', $file));
        }
        if ($isNewFile) {
            $this->prune();
        }
    }

    public function purge(): void
    {
        foreach (glob($this->directory.'/traces-*.ndjson') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function prune(): void
    {
        $oldest = gmdate('Ymd', time() - $this->retentionDays * 86400);
        foreach (glob($this->directory.'/traces-*.ndjson') ?: [] as $file) {
            if (preg_match('/traces-(\d{8})\.ndjson$/', $file, $m) && $m[1] < $oldest) {
                @unlink($file);
            }
        }
    }

    public function find(Criteria $criteria): array
    {
        $result = [];
        foreach ($this->lines() as $line) {
            $trace = json_decode($line, true);
            if (!\is_array($trace) || !isset($trace['traceId'])) {
                continue;
            }
            $summary = Summary::of($trace);
            if (!$this->matches($summary, $trace, $criteria)) {
                continue;
            }
            $result[] = [$trace['start'], $summary];
        }
        usort($result, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return \array_slice(array_column($result, 1), 0, $criteria->limit);
    }

    public function read(string $traceId): ?array
    {
        foreach ($this->lines() as $line) {
            if (!str_contains($line, $traceId)) {
                continue;
            }
            $trace = json_decode($line, true);
            if (\is_array($trace) && ($trace['traceId'] ?? null) === $traceId) {
                return $trace;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $trace
     */
    private function matches(array $summary, array $trace, Criteria $criteria): bool
    {
        if (null !== $criteria->profileToken && ($summary['profile']['token'] ?? null) !== $criteria->profileToken) {
            return false;
        }
        if (null !== $criteria->type && $summary['type'] !== $criteria->type) {
            return false;
        }
        if (null !== $criteria->status && $summary['status'] !== $criteria->status) {
            return false;
        }
        if (null !== $criteria->slowerThanMs && $summary['duration_ms'] < $criteria->slowerThanMs) {
            return false;
        }
        if (null !== $criteria->since && intdiv($trace['start'], 1_000_000_000) < $criteria->since->getTimestamp()) {
            return false;
        }
        if (null !== $criteria->route && !str_contains((string) ($summary['route'] ?? '').' '.$summary['name'], $criteria->route)) {
            return false;
        }

        return true;
    }

    /**
     * @return \Generator<string>
     */
    private function lines(): \Generator
    {
        $files = glob($this->directory.'/traces-*.ndjson') ?: [];
        rsort($files);
        foreach ($files as $file) {
            $handle = @fopen($file, 'r');
            if (false === $handle) {
                continue;
            }
            try {
                while (false !== ($line = fgets($handle))) {
                    $line = trim($line);
                    if ('' !== $line) {
                        yield $line;
                    }
                }
            } finally {
                fclose($handle);
            }
        }
    }
}
