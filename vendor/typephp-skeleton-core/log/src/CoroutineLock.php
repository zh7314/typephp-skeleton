<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/**
 * 协程互斥锁：常驻服务里多个协程同时写同一个文件句柄会互相覆盖缓冲区。
 *
 * 实现用 `Swoole\Coroutine\Channel(1)` 做信号量：
 * - 不在协程上下文（CLI/单元测试）或没有 Swoole 扩展 → `lock()`/`unlock()` 直接返回，
 *   单进程单线程顺序执行本身不会交错；
 * - `Swoole\Lock`（进程级同步锁）在协程里会阻塞整个事件循环，**不能用**。
 */
final class CoroutineLock
{
    private mixed $channel = null;

    private bool $locked = false;

    public function __construct(private readonly float $timeout = 1.0)
    {
    }

    public function lock(): void
    {
        if (!self::inCoroutine()) {
            return;
        }
        if ($this->channel === null) {
            $this->channel = new \Swoole\Coroutine\Channel(1);
            $this->channel->push(true);
        }
        $this->channel->pop($this->timeout);
        $this->locked = true;
    }

    public function unlock(): void
    {
        if (!$this->locked) {
            return;
        }
        $this->locked = false;
        if ($this->channel !== null) {
            $this->channel->push(true);
        }
    }

    public static function inCoroutine(): bool
    {
        if (!extension_loaded('swoole')) {
            return false;
        }
        return \Swoole\Coroutine::getCid() > 0;
    }
}
