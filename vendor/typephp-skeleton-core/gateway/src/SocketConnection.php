<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

use TypePhpSkeleton\Contracts\SocketConnectionInterface;

/**
 * 网关侧一条 WebSocket 连接。
 *
 * 只持有 fd / 节点 / 对端地址与轻量时间戳；uid 绑定与房间索引仍由
 * `ConnectionRegistry` 维护，避免两套事实源。
 */
final class SocketConnection implements SocketConnectionInterface
{
    private bool $closed = false;

    private bool $authenticated = false;

    private ?string $uid = null;

    private readonly float $connectedAt;

    private float $lastSeen;

    public function __construct(
        private readonly \Swoole\WebSocket\Server $server,
        private readonly int $fd,
        private readonly string $nodeId,
        private readonly string $remoteIp,
    ) {
        $now = microtime(true);
        $this->connectedAt = $now;
        $this->lastSeen = $now;
    }

    public function id(): string
    {
        return (string) $this->fd;
    }

    public function fd(): int
    {
        return $this->fd;
    }

    public function nodeId(): string
    {
        return $this->nodeId;
    }

    public function remoteIp(): string
    {
        return $this->remoteIp;
    }

    public function send(string $data): bool
    {
        if ($this->closed) {
            return false;
        }

        $result = $this->server->push($this->fd, $data);

        return $result !== false;
    }

    public function close(): void
    {
        $this->closeWith(1000, 'closed');
    }

    /**
     * 带业务关闭码断开（停机排水用 1012/1013，客户端可据此重连其它节点）。
     */
    public function closeWith(int $code, string $reason = 'closed'): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->server->disconnect($this->fd, $code, $reason);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function authenticate(string $uid): void
    {
        $this->uid = $uid;
        $this->authenticated = true;
        $this->touch();
    }

    public function authenticated(): bool
    {
        return $this->authenticated;
    }

    public function uid(): ?string
    {
        return $this->uid;
    }

    public function touch(): void
    {
        $this->lastSeen = microtime(true);
    }

    public function connectedAt(): float
    {
        return $this->connectedAt;
    }

    public function lastSeen(): float
    {
        return $this->lastSeen;
    }
}
