<?php

namespace ODR\Tests\Support;

/**
 * Removes THIS checkout's test cache entries from Redis, and nothing else.  Uses SCAN + UNLINK on
 * "<test prefix>*"; never FLUSHALL/FLUSHDB/KEYS (Redis holds every dev site's cache).
 */
final class RedisCleaner
{
    /** @return int number of keys removed */
    public static function flushTestPrefix(?string $prefix = null): int
    {
        $prefix ??= TestConfig::cachePrefix();
        if (!str_starts_with($prefix, TestConfig::REDIS_PREFIX_ROOT) || strlen($prefix) <= strlen(TestConfig::REDIS_PREFIX_ROOT))
            throw new \RuntimeException('Refusing to clear Redis keys outside the test prefix: '.$prefix);

        $redis = new \Redis();
        try {
            if (!@$redis->connect('127.0.0.1', 6379, 2.0))
                return 0;   // no Redis, nothing of ours in it
        } catch (\RedisException) {
            return 0;
        }
        $redis->setOption(\Redis::OPT_SCAN, \Redis::SCAN_RETRY);

        $removed = 0;
        $it = null;
        while (($keys = $redis->scan($it, $prefix.'*', 500)) !== false) {
            $mine = array_values(array_filter($keys, static fn($k) => str_starts_with($k, $prefix)));
            if (!empty($mine))
                $removed += (int)$redis->unlink($mine);
            if ($it === 0 || $it === null)
                break;
        }
        return $removed;
    }

    /** Count keys under the test root (any checkout), for the "nothing left behind" check. */
    public static function countAllTestKeys(): int
    {
        $redis = new \Redis();
        try {
            if (!@$redis->connect('127.0.0.1', 6379, 2.0))
                return 0;
        } catch (\RedisException) {
            return 0;
        }
        $redis->setOption(\Redis::OPT_SCAN, \Redis::SCAN_RETRY);
        $n = 0;
        $it = null;
        while (($keys = $redis->scan($it, TestConfig::REDIS_PREFIX_ROOT.'*', 500)) !== false) {
            $n += count($keys);
            if ($it === 0 || $it === null)
                break;
        }
        return $n;
    }
}
