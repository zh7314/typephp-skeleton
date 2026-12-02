<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

use TypePhpSkeleton\Config\Repository;

/**
 * 监听配置（不可变值对象）。
 *
 * `fromConfig()` 经 config 包的 `Repository` 取 `server.*`（常量 + `TYPEPHP_SKELETON_SERVER_*` 覆盖后的终值）；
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
        public readonly bool $reusePort = false,
    ) {
    }

    public static function fromConfig(): self
    {
        $flag = getenv('TYPEPHP_DRAIN_FLAG');
        return new self(
            host: (string) Repository::get('server.listen_host', '0.0.0.0'),
            port: (int) Repository::get('server.listen_port', 8080),
            maxConn: (int) Repository::get('server.max_conn', 8192),
            backlog: (int) Repository::get('server.backlog', 2048),
            maxIdleTime: (int) Repository::get('server.max_idle_time', 60),
            maxCoroutine: (int) Repository::get('server.max_coroutine', 200000),
            gracefulTimeout: (int) Repository::get('server.graceful_timeout', 10),
            drainFlagFile: $flag !== false && $flag !== '' ? $flag : (string) Repository::get('server.drain_flag_file', 'runtime/drain.flag'),
            reusePort: (bool) Repository::get('server.reuse_port', false),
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
