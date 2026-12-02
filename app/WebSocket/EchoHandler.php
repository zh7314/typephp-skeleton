<?php

declare(strict_types=1);

namespace App\WebSocket;

use TypePhpSkeleton\Contracts\ConnectionInterface;
use TypePhpSkeleton\Contracts\WebSocketHandlerInterface;

/**
 * WS 示例：回声 + 轻量协议（D2 验收用，业务语义的样板）。
 *
 * 协议（纯文本，便于 wscat/telnet 手工验）：
 *   ping        → pong
 *   whoami      → {"type":"whoami","id":"...","uid":"..."}
 *   其它任意文本 → 原样回声
 *   以 @uid: 开头 → 定向回给自身（演示 uid 语义，真正转发要走 registry->sendToUid）
 */
final class EchoHandler implements WebSocketHandlerInterface
{
    public function onOpen(ConnectionInterface $connection): void
    {
        $connection->send(json_encode([
            'type' => 'welcome',
            'id' => $connection->id(),
            'pid' => getmypid(),
            'time' => date('c'),
        ], JSON_UNESCAPED_UNICODE) ?: '{"type":"welcome"}');
    }

    public function onMessage(ConnectionInterface $connection, string $data): void
    {
        $text = trim($data);
        if ($text === 'ping') {
            $connection->send('pong');

            return;
        }
        if ($text === 'whoami') {
            $connection->send(json_encode([
                'type' => 'whoami',
                'id' => $connection->id(),
            ], JSON_UNESCAPED_UNICODE) ?: '{"type":"whoami"}');

            return;
        }
        $connection->send('echo:' . $data);
    }

    public function onClose(ConnectionInterface $connection): void
    {
        // 示例不持有业务状态；真实业务在这里清房间/在线表（进程内表随连接一并摘除）
    }
}
