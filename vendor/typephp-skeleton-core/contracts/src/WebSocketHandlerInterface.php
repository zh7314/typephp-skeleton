<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * WebSocket 业务回调。
 *
 * 服务端只负责握手、帧收发与生命周期，业务语义（鉴权、房间、心跳策略）在实现里做。
 * 回调抛出的异常由监听器捕获并记日志，不会打断其它连接。
 */
interface WebSocketHandlerInterface
{
    public function onOpen(ConnectionInterface $connection): void;

    public function onMessage(ConnectionInterface $connection, string $data): void;

    public function onClose(ConnectionInterface $connection): void;
}
