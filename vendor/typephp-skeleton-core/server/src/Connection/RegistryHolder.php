<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Connection;

use TypePhpSkeleton\Server\Relay\SseRelay;

/**
 * 当前进程的连接注册表引用（SSE/WS 通用）。
 *
 * 为什么需要它：注册表在 `HttpServer` 里创建，而「往 SSE 频道推一条消息」的入口是普通 HTTP
 * 控制器；AOT 下没有方便的服务容器，用一个进程级引用把两边接上。
 *
 * 多副本（D5.1）：注册表是进程内的，但 `broadcast()` 会额外经 Redis 中继转发给其它副本，
 * 所以业务只需要调用 `broadcast()`，不用关心「当前连在哪个副本」。
 */
final class RegistryHolder
{
    public static ?ConnectionRegistry $instance = null;

    private static ?SseRelay $relay = null;

    public static function set(ConnectionRegistry $registry, ?SseRelay $relay = null): void
    {
        self::$instance = $registry;
        self::$relay = $relay;
    }

    public static function get(): ?ConnectionRegistry
    {
        return self::$instance;
    }

    public static function relay(): ?SseRelay
    {
        return self::$relay;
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

    public static function reset(): void
    {
        self::$instance = null;
        self::$relay = null;
    }
}
