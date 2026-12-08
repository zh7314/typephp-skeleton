<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;

/**
 * 在线状态（Redis SET：uid → 承载该用户的 gateway 节点集合）。
 *
 * 同一用户多端登录可能落在多个节点，所以用集合而不是单值；
 * 推送时按集合逐个节点 PUBLISH，由各节点投给该 uid 的本地连接。
 * 连接断开只摘除本节点，其它节点上的端不受影响。
 */
final class PresenceStore
{
    public function __construct(private readonly int $ttl)
    {
    }

    public static function fromConfig(): PresenceStore
    {
        return new PresenceStore(max(10, (int) Repository::get('socket.presence_ttl', 90)));
    }

    public function add(string $uid, string $nodeId): void
    {
        if ($uid === '' || $nodeId === '') {
            return;
        }
        $key = SocketKeys::presence($uid);
        Redis::sAdd($key, [$nodeId]);
        Redis::expire($key, $this->ttl);
    }

    public function remove(string $uid, string $nodeId): void
    {
        if ($uid === '' || $nodeId === '') {
            return;
        }
        Redis::sRem(SocketKeys::presence($uid), [$nodeId]);
    }

    /** 心跳/活动续期，防止长时间在线被 TTL 误删 */
    public function touch(string $uid, string $nodeId): void
    {
        if ($uid === '' || $nodeId === '') {
            return;
        }
        Redis::expire(SocketKeys::presence($uid), $this->ttl);
    }

    /**
     * @return list<string>
     */
    public function nodes(string $uid): array
    {
        if ($uid === '') {
            return [];
        }

        return Redis::sMembers(SocketKeys::presence($uid));
    }

    public function isOnline(string $uid): bool
    {
        return $this->nodes($uid) !== [];
    }
}
