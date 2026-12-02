<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter;

/**
 * 进程内固定窗口计数（C6）。
 *
 * **只在本 worker 内有效**：Swoole 多 worker 各算各的，进程重启即清零。
 * 适合「单机开发 / 兜底防刷」，多实例精确限流必须用 `RedisStore`。
 *
 * 固定窗口而非滑动窗口：实现简单、内存 O(1)；代价是窗口边界可能放过接近 2 倍流量，
 * 对登录/发信这类「不需要绝对精确、只要拦住脚本」的场景够用。
 */
class InProcessStore implements RateLimitStoreInterface
{
    /** @var array<string, array{count: int, reset: int}> */
    private array $buckets = [];

    public function hit(string $key, int $window): array
    {
        $now = $this->now();
        $bucket = $this->buckets[$key] ?? null;

        if ($bucket === null || $bucket['reset'] <= $now) {
            $bucket = ['count' => 0, 'reset' => $now + max(1, $window)];
        }

        $bucket['count']++;
        $this->buckets[$key] = $bucket;

        return ['count' => $bucket['count'], 'ttl' => max(0, $bucket['reset'] - $now)];
    }

    public function peek(string $key): array
    {
        $now = $this->now();
        $bucket = $this->buckets[$key] ?? null;
        if ($bucket === null || $bucket['reset'] <= $now) {
            return ['count' => 0, 'ttl' => 0];
        }

        return ['count' => $bucket['count'], 'ttl' => max(0, $bucket['reset'] - $now)];
    }

    public function clear(string $key): void
    {
        unset($this->buckets[$key]);
    }

    /** 时间源独立出来，测试用子类覆盖即可模拟窗口推进，不必真的 sleep */
    protected function now(): int
    {
        return time();
    }
}
