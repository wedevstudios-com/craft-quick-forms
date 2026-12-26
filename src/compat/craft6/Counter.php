<?php

namespace wedevstudios\quickforms\compat\craft6;

use Illuminate\Support\Facades\Cache;

/**
 * Craft 6 only: counts in Laravel's cache, whose increment is atomic on the stores sites use (database, Redis,
 * Memcached, array).
 */
final class Counter
{
    public static function increment(string $key, int $seconds): int
    {
        // add() only writes when the key is missing, so the window's expiry is set once.
        Cache::add($key, 0, $seconds + 1);

        return (int)Cache::increment($key);
    }

    public static function add(string $key, int $seconds): bool
    {
        return Cache::add($key, 1, $seconds);
    }

    public static function get(string $key): int
    {
        return (int)Cache::get($key, 0);
    }
}
