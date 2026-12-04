<?php

declare(strict_types=1);

namespace App\Server;

use TypePhpSkeleton\Contracts\ConnectionInterface;

/**
 * master/worker 模式下的 WebSocket 连接。
 *
 * 与协程版的 `SwooleWebSocketConnection` 区别只在写端：
 * - 协程版：`Swoole\Http\Response::push()`（一条连接一个收帧协程）；
 * - 本类：`Swoole\Server::push($fd, ...)`（帧由 `onMessage` 回调统一收）。
 *
 * 只做「写 + 关」，帧解析、ping/pong、断连检测都由 Swoole 协议层负责。
 */
final class MasterWebSocketConnection implements ConnectionInterface
{
    private bool $closed = false;

    public function __construct(
        private readonly string $connectionId,
        private readonly \Swoole\Server $server,
        private readonly int $fd,
    ) {
    }

    public function id(): string
    {
        return $this->connectionId;
    }

    public function fd(): int
    {
        return $this->fd;
    }

    public function send(string $data): bool
    {
        if ($this->closed) {
            return false;
        }
        try {
            return $this->server->push($this->fd, $data) !== false;
        } catch (\Throwable) {
            // 对端已断：交给上层用返回值判断，不在这里抛
            return false;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            $this->server->close($this->fd);
        } catch (\Throwable) {
            // 已关闭的连接再 close 会抛，忽略
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }
}
