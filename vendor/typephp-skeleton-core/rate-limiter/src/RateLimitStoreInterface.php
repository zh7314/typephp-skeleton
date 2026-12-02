<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter;

/**
 * 计数存储：固定窗口「记一次 + 读 TTL」。
 *
 * 只暴露两个动作，In-process / Redis 两种实现语义必须一致：
 * - `hit()`：当前窗口计数 +1，返回新计数与剩余窗口秒数；
 * - `peek()`：只读当前计数，不 +1（用于 `X-RateLimit-Remaining` 之类的响应头）。
 */
interface RateLimitStoreInterface
{
    /**
     * @return array{count: int, ttl: int} ttl 为该窗口剩余秒数（>=0）
     */
    public function hit(string $key, int $window): array;

    /**
     * @return array{count: int, ttl: int}
     */
    public function peek(string $key): array;

    public function clear(string $key): void;
}
