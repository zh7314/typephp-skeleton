<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Connection;

use TypePhpSkeleton\Server\Relay\RelayTarget;
use TypePhpSkeleton\Server\Relay\SseRelay;
use TypePhpSkeleton\Server\Relay\WsRelay;

/**
 * 当前进程的连接注册表引用（SSE/WS 通用）。
 *
 * 为什么需要它：注册表在 `HttpServer` 里创建，而「往 SSE 频道推一条消息」的入口是普通 HTTP
 * 控制器；AOT 下没有方便的服务容器，用一个进程级引用把两边接上。
 *
 * 多副本：
 *   - SSE（D5.1）：`broadcast()` 额外经 Redis 中继转发给其它副本；
 *   - WS（E 剩余）：`sendToUid()` / `broadcastAll()` 同样先投本副本再发中继，
 *     业务只调这两个方法，不关心「当前连在哪个副本」。
 */
final class RegistryHolder
{
    public static ?ConnectionRegistry $instance = null;

    private static ?SseRelay $relay = null;

    private static ?WsRelay $wsRelay = null;

    public static function set(ConnectionRegistry $registry, ?SseRelay $relay = null): void
    {
        self::$instance = $registry;
        self::$relay = $relay;
    }

    public static function setWsRelay(?WsRelay $relay): void
    {
        self::$wsRelay = $relay;
    }

    public static function get(): ?ConnectionRegistry
    {
        return self::$instance;
    }

    public static function relay(): ?SseRelay
    {
        return self::$relay;
    }

    public static function wsRelay(): ?WsRelay
    {
        return self::$wsRelay;
    }

    /**
     * 广播一条 SSE 消息：先投本副本，再发中继（若启用）。
     *
     * @return array{local:int, relayed:bool} local = 本副本命中连接数；relayed = 是否成功发布到中继
     */
    public static function broadcast(string $group, string $message): array
    {
        $local = self::$instance?->sendToGroup($group, $message) ?? 0;
        $relayed = self::$relay !== null && self::$relay->publish($group, $message);

        return ['local' => $local, 'relayed' => $relayed];
    }

    /**
     * 发给某个 uid 的所有连接（WS）：先投本副本，再发中继覆盖其它副本。
     *
     * @return array{local:int, relayed:bool}
     */
    public static function sendToUid(string $uid, string $message): array
    {
        $local = self::$instance?->sendToUid($uid, $message) ?? 0;
        $relayed = self::$wsRelay !== null && self::$wsRelay->publish(RelayTarget::UID, $uid, $message);

        return ['local' => $local, 'relayed' => $relayed];
    }

    /**
     * 广播给全部 WS 连接（跨副本）：先投本副本，再发中继。
     *
     * @return array{local:int, relayed:bool}
     */
    public static function broadcastAll(string $message): array
    {
        $local = self::$instance?->broadcast($message) ?? 0;
        $relayed = self::$wsRelay !== null && self::$wsRelay->publish(RelayTarget::ALL, '', $message);

        return ['local' => $local, 'relayed' => $relayed];
    }

    public static function reset(): void
    {
        self::$instance = null;
        self::$relay = null;
        self::$wsRelay = null;
    }
}
