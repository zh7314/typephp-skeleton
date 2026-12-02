<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter\Tests\Fixtures;

use TypePhpSkeleton\RateLimiter\InProcessStore;

/**
 * 可手动推进时钟的进程内存储（测试窗口过期，不必 sleep）。
 */
final class FrozenInProcessStore extends InProcessStore
{
    public int $now = 1000;

    protected function now(): int
    {
        return $this->now;
    }
}
