<?php

declare(strict_types=1);

namespace Recorder\Finding;

/**
 * Runs on the read path only. Makes two statements with different values comparable.
 */
final class SqlNormalizer
{
    public static function normalize(string $sql): string
    {
        $sql = preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", '?', $sql) ?? $sql;
        $sql = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $sql) ?? $sql;
        $sql = preg_replace('/\bIN\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i', 'IN (?)', $sql) ?? $sql;
        $sql = preg_replace('/\s+/', ' ', $sql) ?? $sql;

        return trim($sql);
    }
}
