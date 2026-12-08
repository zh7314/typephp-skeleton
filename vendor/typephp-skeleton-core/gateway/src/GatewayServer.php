<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Socket\SocketConfig;

/**
 * 独立 WebSocket 网关入口（`typephp-skeleton gateway` 子命令）。
 *
 * 与 app worker 的职责边界：
 * - gateway：握手、路径校验、一次性票据鉴权、心跳、连接表、在线状态、推送投递；
 * - app worker：业务命令处理（通过 `POST /internal/socket/command` 回调）。
 *
 * 这样业务代码不需要存在于 gateway 进程，gateway 也不认识任何 IM 数据结构。
 */
final class GatewayServer
{
    public static function run(): void
    {
        $config = SocketConfig::fromConfig();
        if (!$config->enabled) {
            echo "gateway: disabled (socket.enabled=false)\n";

            return;
        }
        if (!extension_loaded('swoole')) {
            echo "gateway: swoole extension is required\n";

            return;
        }

        \Swoole\Coroutine::set(['hook_flags' => \SWOOLE_HOOK_ALL]);

        $server = new \Swoole\WebSocket\Server($config->host, $config->port);
        $server->set([
            'worker_num' => $config->workerNum,
            // fd 取模（Swoole 默认）。多个 worker 各自持有连接，nodeId 末尾的 workerId
            // 由 Swoole 分配，路由/presence 仍按 nodeId 精确寻址。
            'dispatch_mode' => 2,
            'open_tcp_nodelay' => true,
            'package_max_length' => $config->maxFrame,
            'enable_coroutine' => true,
            'max_wait_time' => max(1, (int) Repository::get('server.master_max_wait_time', 3)),
            'log_level' => 3,
            'open_websocket_ping_frame' => true,
            'open_websocket_pong_frame' => true,
        ]);

        $server->on('workerStart', static function (\Swoole\WebSocket\Server $srv, int $workerId) use ($config): void {
            GatewayWorker::boot($srv, $workerId, $config);
        });

        $server->on('open', static function (\Swoole\WebSocket\Server $srv, \Swoole\Http\Request $request): void {
            GatewayWorker::handleOpen($srv, $request);
        });

        $server->on('message', static function (\Swoole\WebSocket\Server $srv, \Swoole\WebSocket\Frame $frame): void {
            GatewayWorker::handleMessage($srv, $frame);
        });

        $server->on('close', static function (\Swoole\WebSocket\Server $srv, int $fd, int $reactorId): void {
            GatewayWorker::handleClose($fd);
        });

        $server->on('workerStop', static function (\Swoole\WebSocket\Server $srv, int $workerId): void {
            GatewayWorker::shutdown();
        });

        echo 'gateway: listening on ' . $config->host . ':' . $config->port
            . ' path=' . $config->path
            . ' worker_num=' . $config->workerNum
            . ' dispatch=2'
            . ' pid=' . getmypid() . "\n";

        $server->start();
    }
}
