<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter;

use TypePhpSkeleton\Redis\Redis;

/**
 * Redis 固定窗口计数（C6）：`INCR` + 首次写入时 `EXPIRE`。
 *
 * 原子性说明：`INCR` 本身原子；「count == 1 才 EXPIRE」在极端并发下可能两个协程同时看到 2，
 * 但 key 最多晚一个窗口过期，不会导致漏限流。要严格原子需 Lua `EVAL`，redis 包暂不提供，
 * 这里按「计数准确、过期可能晚一拍」取舍（与 cache 的 `INCRBY` 同一结论）。
 */
final class RedisStore implements RateLimitStoreInterface
{
    public function __construct(private readonly string $prefix = 'rate:')
    {
    }

    public function hit(string $key, int $window): array
    {
        $full = $this->prefix . $key;
        $count = Redis::incr($full);

        if ($count === 1) {
            Redis::expire($full, max(1, $window));
        }

        $ttl = Redis::ttl($full);
        if ($ttl < 0) {
            // key 存在但没有 TTL（上次 EXPIRE 失败 / 手工塞进来的），补一次
            Redis::expire($full, max(1, $window));
            $ttl = max(1, $window);
        }

        return ['count' => $count, 'ttl' => $ttl];
    }

    public function peek(string $key): array
    {
        $full = $this->prefix . $key;
        $raw = Redis::get($full);
        $count = is_string($raw) ? (int) $raw : 0;
        $ttl = $count > 0 ? max(0, Redis::ttl($full)) : 0;

        return ['count' => $count, 'ttl' => $ttl];
    }

    public function clear(string $key): void
    {
        Redis::del([$this->prefix . $key]);
    }
}
