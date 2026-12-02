<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 一条长连接（WebSocket / TCP / SSE 共用）。
 *
 * 实现方负责真正的写操作；注册表只认这个契约，不认识 Swoole 类型。
 * 注意：uid 绑定关系由 `ConnectionRegistry` 维护（`bindUid` / `uidOf`），
 * 不放在连接对象上，避免两个事实源。
 */
interface ConnectionInterface
{
    /** 连接 ID 由服务端分配，进程内唯一 */
    public function id(): string;

    /** 写一段数据；连接已断开返回 false，不抛异常 */
    public function send(string $data): bool;

    /** 主动关闭；重复调用无副作用 */
    public function close(): void;
}
