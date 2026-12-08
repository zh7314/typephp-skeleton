<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

/**
 * 单连接固定窗口限流器。
 *
 * 网关是外部流量的第一跳，所有业务命令最终都会走内部接口和数据库；
 * 这里用进程内计数兜住单连接的突发流量，避免一个异常客户端拖垮整个 worker。
 * 多 worker 各自独立计数（连接本来就归属单个 worker），无需 Redis。
 */
final class RateLimiter
{
    /** @var array<string, array{count: int, reset: float}> */
    private array $buckets = [];

    public function __construct(
        private readonly int $limit,
        private readonly float $window,
    ) {
    }

    /**
     * `$limit <= 0` 表示关闭限流。
     */
    public function allow(string $key, ?float $now = null): bool
    {
        if ($this->limit <= 0) {
            return true;
        }

        if ($now === null) {
            $now = microtime(true);
        }
        $window = max(0.1, $this->window);
        $bucket = $this->buckets[$key] ?? null;

        if ($bucket === null || $now >= $bucket['reset']) {
            $bucket = ['count' => 0, 'reset' => $now + $window];
        }

        $bucket['count']++;
        $this->buckets[$key] = $bucket;

        return $bucket['count'] <= $this->limit;
    }

    /**
     * 连接关闭时清理，避免 bucket 长期驻留。
     */
    public function forget(string $key): void
    {
        unset($this->buckets[$key]);
    }

    public function size(): int
    {
        return count($this->buckets);
    }
}
