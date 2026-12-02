<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Relay;

/**
 * 中继投递目标（WS 跨副本，E 剩余项）。
 *
 * 和 SSE 的差异：SSE 只有「按频道 group 投递」一种语义，WS 业务上需要
 * 「发给某个 uid 的所有设备」和「发给全部连接」，所以目标必须显式带上类型。
 */
final class RelayTarget
{
    public const UID = 'uid';
    public const GROUP = 'group';
    public const ALL = 'all';

    public static function isValid(string $type): bool
    {
        return $type === self::UID || $type === self::GROUP || $type === self::ALL;
    }
}
