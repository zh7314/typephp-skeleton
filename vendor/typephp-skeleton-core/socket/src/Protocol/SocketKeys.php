<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Socket\Protocol;

/**
 * Redis 键名约定（真正的 `redis.key_prefix` 由 `Redis` 门面统一追加）。
 *
 * 集中在这里是为了让 gateway / push / app 三方用同一套命名，避免各写一份字符串。
 */
final class SocketKeys
{
    public const TICKET_PREFIX = 'socket:ticket:';
    public const PRESENCE_PREFIX = 'socket:presence:';
    public const NODE_PREFIX = 'socket:node:';
    public const PUSH_PREFIX = 'socket:push:';
    public const OFFLINE_PREFIX = 'socket:offline:';
    public const CONVERSATION_PREFIX = 'socket:conv:';

    /** 存活节点集合（指标接口遍历用；节点键过期后由接口侧过滤） */
    public const NODES = 'socket:nodes';

    /** 节点指标哈希：commands / rate_limited / pushes / errors / connections */
    public const METRICS_PREFIX = 'socket:metrics:';

    public static function ticket(string $jti): string
    {
        return self::TICKET_PREFIX . $jti;
    }

    public static function presence(string $uid): string
    {
        return self::PRESENCE_PREFIX . $uid;
    }

    public static function node(string $nodeId): string
    {
        return self::NODE_PREFIX . $nodeId;
    }

    public static function nodes(): string
    {
        return self::NODES;
    }

    public static function metrics(string $nodeId): string
    {
        return self::METRICS_PREFIX . $nodeId;
    }

    public static function pushChannel(string $nodeId): string
    {
        return self::PUSH_PREFIX . $nodeId;
    }

    public static function offline(string $uid): string
    {
        return self::OFFLINE_PREFIX . $uid;
    }

    /** 会话成员集合（业务写入 uid，推送时按在线状态展开） */
    public static function conversation(string $conversationId): string
    {
        return self::CONVERSATION_PREFIX . $conversationId;
    }
}
