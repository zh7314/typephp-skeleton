<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;

/**
 * 网关节点注册表（Redis）：用于运维观察「当前有哪些 gateway 节点、各承载多少连接」。
 *
 * 只做登记与心跳续期，不参与消息路由——路由直接靠 presence 里的节点集合，
 * 少一次间接查表。
 *
 * 指标与节点信息分开存：节点 JSON 是「活着的证据」（短 TTL），指标哈希是计数器
 * （稍长 TTL），接口遍历 `socket:nodes` 集合后按节点键是否存活过滤强杀残留。
 */
final class NodeRegistry
{
    public function __construct(private readonly int $ttl)
    {
    }

    public static function fromConfig(): NodeRegistry
    {
        return new NodeRegistry(max(10, (int) Repository::get('socket.presence_ttl', 90)));
    }

    /**
     * @param array<string, int> $metrics
     */
    public function register(string $nodeId, int $connections = 0, array $metrics = []): void
    {
        $this->write($nodeId, $connections, $metrics);
    }

    /**
     * @param array<string, int> $metrics
     */
    public function heartbeat(string $nodeId, int $connections, array $metrics = []): void
    {
        $this->write($nodeId, $connections, $metrics);
    }

    public function unregister(string $nodeId): void
    {
        Redis::del([SocketKeys::node($nodeId), SocketKeys::metrics($nodeId)]);
        Redis::sRem(SocketKeys::nodes(), [$nodeId]);
    }

    /**
     * @param array<string, int> $metrics
     */
    private function write(string $nodeId, int $connections, array $metrics): void
    {
        $payload = json_encode([
            'node' => $nodeId,
            'connections' => $connections,
            'pid' => getmypid(),
            'updated_at' => time(),
        ], JSON_UNESCAPED_UNICODE);

        if (is_string($payload)) {
            Redis::set(SocketKeys::node($nodeId), $payload, $this->ttl);
        }
        Redis::sAdd(SocketKeys::nodes(), [$nodeId]);

        if ($metrics !== []) {
            Redis::hSet(SocketKeys::metrics($nodeId), $metrics);
            // 比节点键多留一段时间，便于节点刚消失时还能看到最后一次计数。
            Redis::expire(SocketKeys::metrics($nodeId), $this->ttl * 4);
        }
    }
}
