<?php

declare(strict_types=1);

namespace Recorder\Reader;

use Recorder\Finding\SqlNormalizer;

/**
 * Compact tier: a span tree where identical sibling statements collapse into one node.
 */
final class TraceView
{
    private const HIDDEN = ['exception.stacktrace'];

    /**
     * @param array<string, mixed> $trace
     *
     * @return array<string, mixed>
     */
    public static function tree(array $trace): array
    {
        $children = [];
        foreach ($trace['spans'] as $span) {
            $children[$span['parentId'] ?? ''][] = $span;
        }
        $root = $trace['spans'][0] ?? null;
        if (null === $root) {
            return [];
        }

        return self::node($root, $children);
    }

    /**
     * @param array<string, mixed>                      $span
     * @param array<string, list<array<string, mixed>>> $children
     *
     * @return array<string, mixed>
     */
    private static function node(array $span, array $children): array
    {
        $node = [
            'spanId' => $span['spanId'],
            'name' => $span['name'],
            'duration_ms' => round($span['duration'] / 1e6, 3),
            'status' => $span['status'],
            'attributes' => array_diff_key($span['attributes'], array_flip(self::HIDDEN)),
        ];
        $groups = [];
        foreach ($children[$span['spanId']] ?? [] as $child) {
            $sql = $child['attributes']['db.query.text'] ?? null;
            $key = \is_string($sql) ? $child['name'].'|'.SqlNormalizer::normalize($sql) : $child['spanId'];
            $groups[$key][] = $child;
        }
        $out = [];
        foreach ($groups as $group) {
            $first = self::node($group[0], $children);
            if (\count($group) > 1) {
                $first['repetitions'] = \count($group);
                $first['total_duration_ms'] = round(array_sum(array_column($group, 'duration')) / 1e6, 3);
            }
            $out[] = $first;
        }
        if ([] !== $out) {
            $node['children'] = $out;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $trace
     *
     * @return array<string, mixed>|null
     */
    public static function span(array $trace, string $spanId): ?array
    {
        foreach ($trace['spans'] as $span) {
            if ($span['spanId'] === $spanId) {
                return $span;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     */
    public static function renderTree(array $node, int $depth = 0): string
    {
        $line = str_repeat('  ', $depth).$node['name'].'  '.$node['duration_ms'].' ms';
        if (isset($node['repetitions'])) {
            $line .= '  x'.$node['repetitions'].' (total '.$node['total_duration_ms'].' ms)';
        }
        if ('error' === $node['status']) {
            $line .= '  [error]';
        }
        $text = $line."\n";
        foreach ($node['children'] ?? [] as $child) {
            $text .= self::renderTree($child, $depth + 1);
        }

        return $text;
    }
}
