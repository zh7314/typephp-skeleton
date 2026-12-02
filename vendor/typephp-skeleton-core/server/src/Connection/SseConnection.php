<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Connection;

use TypePhpSkeleton\Contracts\ConnectionInterface;

/**
 * SSE 连接：写入走每连接一个有界队列，只有监听器那个协程真正写 socket。
 *
 * 为什么不让 `send()` 直接 `$response->write()`：SSE 的推送来自别的协程（广播、定时任务），
 * 多个协程同时写同一个 HTTP 响应会交错出半行 `data:`；队列把写操作收敛到单一协程。
 */
final class SseConnection implements ConnectionInterface
{
    /** 队列里的关闭哨兵（用不可见字符，避免和正常消息冲突） */
    public const CLOSE_SENTINEL = "\0close";

    private readonly \Swoole\Coroutine\Channel $queue;

    private bool $closed = false;

    public function __construct(
        private readonly string $connectionId,
        int $queueSize = 64,
    ) {
        $this->queue = new \Swoole\Coroutine\Channel($queueSize > 0 ? $queueSize : 64);
    }

    public function id(): string
    {
        return $this->connectionId;
    }

    /** 队列满或已关闭返回 false：SSE 允许丢消息，不能阻塞广播方 */
    public function send(string $data): bool
    {
        if ($this->closed) {
            return false;
        }

        return $this->queue->push($data, 0.05) !== false;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->queue->push(self::CLOSE_SENTINEL, 0.05);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * 取一条待发消息。
     *
     * @return string|null '' = 超时（该发心跳了）；null = 连接已关闭；其它 = 待发消息
     */
    public function next(float $timeoutSeconds): ?string
    {
        $value = $this->queue->pop($timeoutSeconds);
        if ($value === false) {
            return '';
        }
        if ($value === self::CLOSE_SENTINEL) {
            $this->closed = true;

            return null;
        }

        return (string) $value;
    }
}
