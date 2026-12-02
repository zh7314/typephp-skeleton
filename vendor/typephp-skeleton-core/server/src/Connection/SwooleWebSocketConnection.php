<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Connection;

use TypePhpSkeleton\Contracts\ConnectionInterface;

/**
 * 基于 Swoole 协程 HTTP 响应升级出来的 WebSocket 连接。
 *
 * 只做「写 + 关」，不认识业务；帧解析与 ping/pong 由 Swoole 负责。
 */
final class SwooleWebSocketConnection implements ConnectionInterface
{
    private bool $closed = false;

    public function __construct(
        private readonly string $connectionId,
        private readonly \Swoole\Http\Response $response,
    ) {
    }

    public function id(): string
    {
        return $this->connectionId;
    }

    public function send(string $data): bool
    {
        if ($this->closed) {
            return false;
        }
        try {
            return $this->response->push($data) !== false;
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
            $this->response->close();
        } catch (\Throwable) {
            // 已关闭的连接再 close 会抛，忽略
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }
}
