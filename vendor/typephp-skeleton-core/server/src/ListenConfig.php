<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

/**
 * 监听配置（不可变值对象）。
 *
 * 全部来自 `Config\Server` 常量；server 包本身不读配置文件，便于单测直接构造。
 */
final class ListenConfig
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly int $maxConn,
        public readonly int $backlog,
        public readonly int $maxIdleTime,
        public readonly int $maxCoroutine,
        public readonly int $gracefulTimeout,
        public readonly string $drainFlagFile = '',
    ) {
    }

    public static function fromConfig(): self
    {
        $flag = getenv('TYPEPHP_DRAIN_FLAG');
        return new self(
            host: \Config\Server::LISTEN_HOST,
            port: (int) \Config\Server::LISTEN_PORT,
            maxConn: (int) \Config\Server::MAX_CONN,
            backlog: (int) \Config\Server::BACKLOG,
            maxIdleTime: (int) \Config\Server::MAX_IDLE_TIME,
            maxCoroutine: (int) \Config\Server::MAX_COROUTINE,
            gracefulTimeout: (int) \Config\Server::GRACEFUL_TIMEOUT,
            drainFlagFile: $flag !== false && $flag !== '' ? $flag : \Config\Server::DRAIN_FLAG_FILE,
        );
    }

    public function address(): string
    {
        return $this->host . ':' . $this->port;
    }

    /** @return array<string, mixed> 直接喂给 \Swoole\Coroutine\Http\Server::set() */
    public function toServerSettings(): array
    {
        return [
            'max_conn' => $this->maxConn,
            'backlog' => $this->backlog,
            'open_tcp_nodelay' => true,
            'max_idle_time' => $this->maxIdleTime,
        ];
    }

    /** 配置自检：端口/并发/超时必须为正，端口在 1–65535 之间 */
    public function isValid(): bool
    {
        return $this->port >= 1 && $this->port <= 65535
            && $this->maxConn > 0
            && $this->backlog > 0
            && $this->maxCoroutine > 0
            && $this->gracefulTimeout >= 0;
    }
}
