<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Listener;

use TypePhpSkeleton\Contracts\WebSocketHandlerInterface;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Connection\SwooleWebSocketConnection;
use TypePhpSkeleton\Server\Heartbeat;

/**
 * WebSocket 监听器：在同一个 HTTP 监听器内按路径做 upgrade（SP3 的验证点）。
 *
 * 分工：
 *   - 这里只做握手、建连接、收帧循环、断连摘索引；
 *   - 业务回调（鉴权 / 房间 / 回包）由 WebSocketHandlerInterface 实现；
 *   - connectionId 用随机 hex 分配，uid 由 `?uid=` 查询参数带入（业务鉴权后应改用 token 解析）。
 *
 * ⚠️ 收帧方式（SP3 实测结论）：
 *   Swoole 6.3.1-dev 的 `Swoole\Http\Response` **没有 `on()` 方法**，`$response->on('message', ...)` 会
 *   直接 `Call to undefined method`。协程 HTTP Server 的 WS 必须用阻塞的 `recv()` 循环收帧。
 *   因此每条 WS 连接占一个协程（阻塞在 recv 上），长连接不参与 InFlight 计数。
 *
 * 心跳（2026-12-02 统一到 `Heartbeat`）：`recv()` 以心跳间隔为超时；超时说明这段时间一帧都没来，
 * 到点就 `ping()` 探活，`ping()` 返回 false 即认为对端已断。这样空闲连接最迟一个间隔就能被发现，
 * 不再依赖写死的 30 秒。
 */
final class WebSocketListener
{
    public function __construct(
        private readonly string $path,
        private readonly WebSocketHandlerInterface $handler,
        private readonly ConnectionRegistry $registry,
        private readonly float $heartbeatSeconds = 15.0,
    ) {
    }

    /** 是不是本监听器该接的 WS 升级请求 */
    public function matches(\Swoole\Http\Request $request): bool
    {
        return $this->matchesPath(
            (string) ($request->server['request_uri'] ?? ''),
            (string) ($request->header['upgrade'] ?? ''),
        );
    }

    /** 纯字符串判断（便于单测，不依赖 Swoole 的 Request 实例） */
    public function matchesPath(string $uri, string $upgradeHeader): bool
    {
        $queryAt = strpos($uri, '?');
        $path = $queryAt === false ? $uri : substr($uri, 0, $queryAt);
        if ($path !== $this->path) {
            return false;
        }

        return strtolower($upgradeHeader) === 'websocket';
    }

    public function upgrade(\Swoole\Http\Request $request, \Swoole\Http\Response $response): void
    {
        $response->upgrade();

        $connection = new SwooleWebSocketConnection(bin2hex(random_bytes(8)), $response);
        $uid = (string) ($request->get['uid'] ?? '');
        $this->registry->add($connection, $uid === '' ? null : $uid);

        echo 'ws: open id=' . $connection->id() . ' uid=' . ($uid === '' ? '-' : $uid)
            . ' total=' . $this->registry->count() . "\n";

        try {
            $this->handler->onOpen($connection);
        } catch (\Throwable $e) {
            echo 'ws: onOpen error id=' . $connection->id() . ' ' . $e->getMessage() . "\n";
        }

        $handler = $this->handler;
        $registry = $this->registry;
        $heartbeatSeconds = $this->heartbeatSeconds;

        // 每条连接一个收帧协程：recv 阻塞期间该协程挂起，不占 CPU
        \Swoole\Coroutine::create(static function () use ($response, $connection, $handler, $registry, $heartbeatSeconds): void {
            $heartbeat = new Heartbeat($heartbeatSeconds);
            while (true) {
                $frame = $response->recv($heartbeat->interval());
                if ($frame === false) {
                    // 超时 = 整个间隔没收到任何帧：到点就 ping 探活，对端已断时 ping 返回 false
                    if (!$heartbeat->due()) {
                        continue;
                    }
                    if (!$response->ping()) {
                        break;
                    }
                    $heartbeat->touch();
                    continue;
                }
                $heartbeat->touch();
                if ($frame === '' || $frame === null) {
                    break;
                }
                if ($frame instanceof \Swoole\WebSocket\Frame) {
                    if ($frame->opcode === \WEBSOCKET_OPCODE_CLOSE) {
                        break;
                    }
                    if ($frame->opcode === \WEBSOCKET_OPCODE_PING) {
                        $response->push('', \WEBSOCKET_OPCODE_PONG);
                        continue;
                    }
                    $data = (string) $frame->data;
                } else {
                    $data = (string) $frame;
                }
                try {
                    $handler->onMessage($connection, $data);
                } catch (\Throwable $e) {
                    echo 'ws: onMessage error id=' . $connection->id() . ' ' . $e->getMessage() . "\n";
                }
            }

            $registry->remove($connection->id());
            try {
                $handler->onClose($connection);
            } catch (\Throwable $e) {
                echo 'ws: onClose error id=' . $connection->id() . ' ' . $e->getMessage() . "\n";
            }
            echo 'ws: close id=' . $connection->id() . ' total=' . $registry->count() . "\n";
        });
    }
}
