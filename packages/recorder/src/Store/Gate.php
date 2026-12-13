<?php

declare(strict_types=1);

namespace Recorder\Store;

/**
 * A time based latch that survives the end of a PHP process.
 * php-fpm gives every request a fresh process, so a static property cannot remember that Redis was down a second ago.
 * The state is the mtime of a marker file in the temp directory: one stat() call on the hot path.
 */
final class Gate
{
    public static function isTripped(string $name, int $seconds): bool
    {
        $mtime = @filemtime(self::path($name));

        return false !== $mtime && $mtime + $seconds > time();
    }

    public static function trip(string $name): void
    {
        @touch(self::path($name));
        clearstatcache(true, self::path($name));
    }

    public static function reset(string $name): void
    {
        @unlink(self::path($name));
        clearstatcache(true, self::path($name));
    }

    private static function path(string $name): string
    {
        return sys_get_temp_dir().'/recorder-gate-'.hash('xxh3', $name);
    }
}
