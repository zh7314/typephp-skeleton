<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter;

/**
 * 一次限流判定的结果（只读，可直接 `toArray()` 进 JSON）。
 */
final class RateLimitResult
{
    public function __construct(
        public readonly bool $allowed,
        public readonly int $limit,
        public readonly int $remaining,
        public readonly int $retryAfter,
        public readonly int $resetAt,
        public readonly int $count,
    ) {
    }

    /** @return array<string, int|bool> */
    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'limit' => $this->limit,
            'remaining' => $this->remaining,
            'retry_after' => $this->retryAfter,
            'reset_at' => $this->resetAt,
            'count' => $this->count,
        ];
    }
}
