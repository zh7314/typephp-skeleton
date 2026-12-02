<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Connection;

/**
 * 当前进程的连接注册表引用（SSE/WS 通用）。
 *
 * 为什么需要它：注册表在 `HttpServer` 里创建，而「往 SSE 频道推一条消息」的入口是普通 HTTP
 * 控制器；AOT 下没有方便的服务容器，用一个进程级引用把两边接上。
 *
 * ⚠️ 只在当前进程有效：多副本下每个副本各一份，`sendToGroup` 只覆盖本副本。
 */
final class RegistryHolder
{
    public static ?ConnectionRegistry $instance = null;

    public static function set(ConnectionRegistry $registry): void
    {
        self::$instance = $registry;
    }

    public static function get(): ?ConnectionRegistry
    {
        return self::$instance;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }
}
