<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

/**
 * 在途请求计数（优雅停机用）。
 *
 * 单进程 + 事件循环，`++/--` 不会被协程切换打断，普通 int 即可，不需要原子量。
 */
final class InFlight
{
    private int $count = 0;
    private bool $draining = false;

    public function enter(): void
    {
        ++$this->count;
    }

    public function leave(): void
    {
        if ($this->count > 0) {
            --$this->count;
        }
    }

    public function count(): int
    {
        return $this->count;
    }

    public function isIdle(): bool
    {
        return $this->count === 0;
    }

    public function beginDrain(): void
    {
        $this->draining = true;
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    /**
     * 等到在途归零或超时。
     *
     * @param callable(float): void $sleep 休眠实现（单测注入空实现，生产传协程 sleep）
     * @return bool 是否在超时前排空
     */
    public function waitUntilIdle(float $timeoutSeconds, callable $sleep): bool
    {
        if ($this->count === 0) {
            return true;
        }
        $deadline = microtime(true) + $timeoutSeconds;
        while ($this->count > 0) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            $sleep(0.005);
        }
        return true;
    }
}
