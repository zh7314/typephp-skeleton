<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

use TypePhpSkeleton\Contracts\HttpHandlerInterface;
use TypePhpSkeleton\Contracts\WebSocketHandlerInterface;
use TypePhpSkeleton\Server\Tcp\TcpConfig;
use TypePhpSkeleton\Server\Timer\TimerService;

/**
 * 服务生命周期门面：kernel 只调这一个入口。
 *
 * 装配顺序：配置自检 → 建监听器（HTTP / WS / Timer）→ 起协程事件循环。
 */
final class ServerManager
{
    public static function run(
        HttpHandlerInterface $handler,
        ListenConfig $config,
        bool $compression = true,
        ?WebSocketHandlerInterface $webSocket = null,
        string $webSocketPath = '/ws',
        ?TimerService $timers = null,
        ?SseConfig $sse = null,
        ?\TypePhpSkeleton\Server\Relay\SseRelay $relay = null,
        ?TcpConfig $tcp = null,
        ?\TypePhpSkeleton\Contracts\TcpHandlerInterface $tcpHandler = null,
        float $webSocketHeartbeat = 15.0,
        ?\TypePhpSkeleton\Server\Relay\WsRelay $wsRelay = null,
    ): void {
        if (!$config->isValid()) {
            echo 'serve: 监听配置非法（port=' . $config->port . ', max_conn=' . $config->maxConn
                . ', graceful_timeout=' . $config->gracefulTimeout . "）\n";
            return;
        }
        (new HttpServer(
            $config,
            $handler,
            $compression,
            $webSocket,
            $webSocketPath,
            $timers,
            $sse,
            $relay,
            $tcp,
            $tcpHandler,
            $webSocketHeartbeat,
            $wsRelay,
        ))->run();
    }
}
