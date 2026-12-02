<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter;

/**
 * 限流门面（C6）：固定窗口，「窗口内第 N+1 次拒绝」。
 *
 * 与存储解耦：`InProcessStore` 单机兜底，`RedisStore` 多实例精确限流；
 * 判定逻辑（remaining / retryAfter / resetAt）只写一份，换存储不换语义。
 */
final class RateLimiter
{
    public function __construct(
        private readonly RateLimitStoreInterface $store,
        private readonly int $limit = 60,
        private readonly int $window = 60,
        private readonly string $prefix = 'rate:',
    ) {
    }

    /**
     * 记一次并判定。第 `limit + 1` 次起 `allowed=false`，`retryAfter` 为窗口剩余秒数。
     */
    public function attempt(string $key): RateLimitResult
    {
        $hit = $this->store->hit($this->prefix . $key, $this->window);
        $count = $hit['count'];
        $ttl = $hit['ttl'];
        $allowed = $count <= $this->limit;

        return new RateLimitResult($allowed, $this->limit, max(0, $this->limit - $count), $allowed ? 0 : max(1, $ttl), time() + max(0, $ttl), $count);
    }

    /**
     * 只读当前状态（不计数），用于响应头或管理端展示。
     */
    public function check(string $key): RateLimitResult
    {
        $peek = $this->store->peek($this->prefix . $key);
        $count = $peek['count'];
        $ttl = $peek['ttl'];
        $allowed = $count < $this->limit;

        return new RateLimitResult($allowed, $this->limit, max(0, $this->limit - $count), $allowed ? 0 : max(1, $ttl), time() + max(0, $ttl), $count);
    }

    /** 清零某个键（测试 / 管理员解封） */
    public function reset(string $key): void
    {
        $this->store->clear($this->prefix . $key);
    }

    public function limit(): int
    {
        return $this->limit;
    }

    public function window(): int
    {
        return $this->window;
    }
}
