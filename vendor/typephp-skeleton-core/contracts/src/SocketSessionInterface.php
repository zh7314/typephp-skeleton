<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 已完成鉴权的 socket 会话（uid + 连接 + 节点）。
 *
 * 网关只负责把票据解析成这个值对象，真正的会话数据（昵称、房间列表等）
 * 由业务层按 uid 自行存储；这里刻意保持最小，避免把 IM 语义带进基础组件。
 */
interface SocketSessionInterface
{
    public function connectionId(): string;

    public function uid(): string;

    public function nodeId(): string;

    /**
     * 票据里携带的附加声明（登录时写入的非敏感信息，如设备、客户端版本）。
     *
     * @return array<string, mixed>
     */
    public function claims(): array;
}
