<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

use TypePhpSkeleton\Contracts\HttpHandlerInterface;
use TypePhpSkeleton\Contracts\WebSocketHandlerInterface;

/**
 * 服务生命周期门面：kernel 只调这一个入口。
 *
 * 装配顺序：配置自检 → 建监听器 → 起协程事件循环。
 */
final class ServerManager
{
    public static function run(
        HttpHandlerInterface $handler,
        ListenConfig $config,
        bool $compression = true,
        ?WebSocketHandlerInterface $webSocket = null,
        string $webSocketPath = '/ws',
    ): void {
        if (!$config->isValid()) {
            echo 'serve: 监听配置非法（port=' . $config->port . ', max_conn=' . $config->maxConn
                . ', graceful_timeout=' . $config->gracefulTimeout . "）\n";
            return;
        }
        (new HttpServer($config, $handler, $compression, $webSocket, $webSocketPath))->run();
    }
}
