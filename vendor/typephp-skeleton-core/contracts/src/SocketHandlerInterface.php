<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * Socket 业务回调（对标 `WebSocketHandlerInterface`，但状态由 `SocketConnectionInterface` 携带）。
 *
 * 回调抛出的异常由网关监听器捕获并记日志，不会打断其它连接。
 */
interface SocketHandlerInterface
{
    public function onOpen(SocketConnectionInterface $connection): void;

    public function onMessage(SocketConnectionInterface $connection, string $data): void;

    public function onClose(SocketConnectionInterface $connection): void;
}
