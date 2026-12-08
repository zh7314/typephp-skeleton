<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 面向 socket 长连接网关的一条连接。
 *
 * 在 `ConnectionInterface` 之上补充网关路由所需的元数据：每条连接归属哪个
 * gateway 节点、对端地址。业务层的 UI 绑定关系仍由 `ConnectionRegistry`
 * 维护（`bindUid`），不在这里放第二份事实源。
 */
interface SocketConnectionInterface extends ConnectionInterface
{
    /** 所属网关节点 ID（多 worker / 多实例时用于推送寻址） */
    public function nodeId(): string;

    /** 对端 IP（限流、审计、调试用） */
    public function remoteIp(): string;
}
