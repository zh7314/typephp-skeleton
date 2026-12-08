<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Socket;

use TypePhpSkeleton\Config\Repository;

/**
 * socket 组件配置快照（从 `Config\Repository` 一次性读出）。
 *
 * 组件包不能 `use Config\*`（分层约束 D2），所以统一在这里把 `socket.*` 收敛成
 * 强类型字段；app 配置类只负责常量与 Registry 登记。
 */
final class SocketConfig
{
    /**
     * @param array<int, string> $internalUrls
     */
    private function __construct(
        public readonly bool $enabled,
        public readonly string $host,
        public readonly int $port,
        public readonly string $path,
        public readonly int $workerNum,
        public readonly int $maxFrame,
        public readonly float $heartbeatSeconds,
        public readonly float $authTimeout,
        public readonly string $ticketSecret,
        public readonly int $ticketTtl,
        public readonly string $nodeId,
        public readonly array $internalUrls,
        public readonly string $internalToken,
        public readonly float $internalTimeout,
        public readonly int $presenceTtl,
        public readonly int $offlineQueueMax,
        public readonly int $offlineQueueTtl,
        public readonly int $rateLimit,
        public readonly float $rateWindow,
    ) {
    }

    public static function fromConfig(): SocketConfig
    {
        $urls = [];
        $rawUrls = Repository::get('socket.internal_urls', []);
        if (is_array($rawUrls)) {
            foreach ($rawUrls as $url) {
                if (is_string($url) && trim($url) !== '') {
                    $urls[] = rtrim(trim($url), '/');
                }
            }
        }

        return new SocketConfig(
            (bool) Repository::get('socket.enabled', true),
            (string) Repository::get('socket.host', '0.0.0.0'),
            (int) Repository::get('socket.port', 9503),
            (string) Repository::get('socket.path', '/socket'),
            max(1, (int) Repository::get('socket.worker_num', 1)),
            max(1024, (int) Repository::get('socket.max_frame', 1048576)),
            max(1.0, (float) Repository::get('socket.heartbeat_seconds', 15.0)),
            max(1.0, (float) Repository::get('socket.auth_timeout', 10.0)),
            (string) Repository::get('socket.ticket_secret', ''),
            max(1, (int) Repository::get('socket.ticket_ttl', 60)),
            (string) Repository::get('socket.node_id', ''),
            $urls,
            (string) Repository::get('socket.internal_token', ''),
            max(0.1, (float) Repository::get('socket.internal_timeout', 1.0)),
            max(10, (int) Repository::get('socket.presence_ttl', 90)),
            max(0, (int) Repository::get('socket.offline_queue_max', 100)),
            max(0, (int) Repository::get('socket.offline_queue_ttl', 604800)),
            max(0, (int) Repository::get('socket.rate_limit', 60)),
            max(0.1, (float) Repository::get('socket.rate_window', 10.0)),
        );
    }

    /**
     * 网关节点 ID：显式配置优先，否则 `hostname#workerId`。
     */
    public static function nodeIdFor(string $configured, int $workerId): string
    {
        if ($configured !== '') {
            return $configured . '#' . $workerId;
        }

        return gethostname() . '#' . $workerId;
    }
}
