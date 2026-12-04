<?php

declare(strict_types=1);

namespace App\Server;

use TypePhpSkeleton\Contracts\WebSocketHandlerInterface;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;

/**
 * master/worker 模式下的 WebSocket 监听器。
 *
 * 进程模型决定了接法：
 * - 协程版用 `Coroutine\Http\Server` + `$response->recv()` 阻塞收帧，一条连接一个协程；
 * - master 模式用 `Swoole\WebSocket\Server`（`Http\Server` 的超集），握手、ping/pong、
 *   收帧、断连都交给协议层，业务只在 `onOpen / onMessage / onClose` 里接。
 *
 * 路径过滤放在 `onOpen`：C 层握手发生在进入 PHP 之前，非 `/ws` 的升级请求会先 101 再被立即关闭。
 * 这是 `Swoole\WebSocket\Server` 的固有语义（`Http\Server` 手动 upgrade 才能先判路径，但不支持
 * `websocket_ping_interval`，无法做服务端心跳，实测见文档 §16.5）。
 *
 * 连接 id 直接用 fd（同一 worker 内唯一）：帧回调只给 fd，用 fd 做 key 免去一次映射。
 * fd 不能跨 worker 复用，所以连接注册表仍是每 worker 一份，跨 worker 投递走 `WsRelay`。
 */
final class MasterWebSocketListener
{
    /** @var array<int, MasterWebSocketConnection> */
    private array $connections = [];

    /** @var array<int, float> fd => 最近一次收到帧（含 pong）的时间 */
    private array $lastSeen = [];

    /** @var array<int, float> fd => 已发出 ping、等待 pong 的时间 */
    private array $pingSentAt = [];

    public function __construct(
        private readonly \Swoole\Server $server,
        private readonly string $path,
        private readonly WebSocketHandlerInterface $handler,
        private readonly ConnectionRegistry $registry,
    ) {
    }

    /** 纯字符串判断（便于单测，不依赖 Swoole 的 Request 实例） */
    public static function matchesPath(string $path, string $uri): bool
    {
        if ($path === '') {
            return false;
        }
        $queryAt = strpos($uri, '?');

        return ($queryAt === false ? $uri : substr($uri, 0, $queryAt)) === $path;
    }

    public function onOpen(\Swoole\Http\Request $request): void
    {
        $fd = (int) ($request->fd ?? 0);
        if ($fd <= 0) {
            echo "ws: open failed, connection fd unavailable\n";

            return;
        }

        $uri = (string) ($request->server['request_uri'] ?? '');
        if (!self::matchesPath($this->path, $uri)) {
            // 非 WS 路径的升级请求：回 1008（policy violation）后断开，别让它挂在 worker 上
            echo 'ws: reject upgrade fd=' . $fd . ' uri=' . $uri . "\n";
            try {
                $this->server->push($fd, 'websocket is served on ' . $this->path, \WEBSOCKET_OPCODE_TEXT);
                $this->server->close($fd);
            } catch (\Throwable) {
                // 已断开
            }

            return;
        }

        $connection = new MasterWebSocketConnection((string) $fd, $this->server, $fd);
        $this->connections[$fd] = $connection;
        $this->lastSeen[$fd] = microtime(true);
        $uid = (string) ($request->get['uid'] ?? '');
        $this->registry->add($connection, $uid === '' ? null : $uid);

        echo 'ws: open fd=' . $fd . ' uid=' . ($uid === '' ? '-' : $uid)
            . ' pid=' . getmypid() . ' total=' . $this->registry->count() . "\n";

        try {
            $this->handler->onOpen($connection);
        } catch (\Throwable $e) {
            echo 'ws: onOpen error fd=' . $fd . ' ' . $e->getMessage() . "\n";
        }
    }

    public function onMessage(\Swoole\WebSocket\Frame $frame): void
    {
        $fd = (int) $frame->fd;
        $connection = $this->connections[$fd] ?? null;
        if ($connection === null) {
            return;
        }
        $now = microtime(true);
        $this->lastSeen[$fd] = $now;
        unset($this->pingSentAt[$fd]);

        $opcode = (int) $frame->opcode;
        // CLOSE 帧之后 Swoole 一定会再发 onClose，这里不重复触发业务 onClose
        if ($opcode === \WEBSOCKET_OPCODE_CLOSE) {
            return;
        }
        // 客户端 ping：回 pong（开了 open_websocket_ping_frame 后协议层不再自动回）
        if ($opcode === \WEBSOCKET_OPCODE_PING) {
            try {
                $this->server->push($fd, '', \WEBSOCKET_OPCODE_PONG);
            } catch (\Throwable) {
                // 对端刚断
            }

            return;
        }
        // pong 只用于心跳记账，不进业务
        if ($opcode === \WEBSOCKET_OPCODE_PONG) {
            return;
        }
        try {
            $this->handler->onMessage($connection, (string) $frame->data);
        } catch (\Throwable $e) {
            echo 'ws: onMessage error fd=' . $fd . ' ' . $e->getMessage() . "\n";
        }
    }

    /**
     * 服务端心跳：空闲超过 timeout 发 PING；发过 PING 再等一个 timeout 还没 PONG 就断开。
     *
     * 为什么不用 Swoole 的 `websocket_ping_interval`：这个构建里没有该配置（实测判为
     * unsupported option），只能用 TimerService 自己发帧；PONG 由 onMessage 收。
     */
    public function heartbeat(float $timeoutSeconds): void
    {
        if ($timeoutSeconds <= 0) {
            return;
        }
        $now = microtime(true);
        foreach (array_keys($this->connections) as $fd) {
            $connection = $this->connections[$fd] ?? null;
            if ($connection === null) {
                continue;
            }
            $pending = $this->pingSentAt[$fd] ?? 0.0;
            if ($pending > 0.0) {
                if ($now - $pending >= $timeoutSeconds) {
                    echo 'ws: heartbeat timeout fd=' . $fd . "\n";
                    $connection->close();
                }
                continue;
            }
            $seen = $this->lastSeen[$fd] ?? $now;
            if ($now - $seen < $timeoutSeconds) {
                continue;
            }
            try {
                $sent = $this->server->push($fd, '', \WEBSOCKET_OPCODE_PING);
            } catch (\Throwable) {
                $sent = false;
            }
            if ($sent === false) {
                $connection->close();
                continue;
            }
            $this->pingSentAt[$fd] = $now;
        }
    }

    public function onClose(int $fd): void
    {
        $connection = $this->connections[$fd] ?? null;
        if ($connection === null) {
            // HTTP keep-alive 连接关闭也会走到 on('close')，不是 WS 就静默跳过
            return;
        }
        unset($this->connections[$fd]);
        unset($this->lastSeen[$fd]);
        unset($this->pingSentAt[$fd]);
        $this->registry->remove((string) $fd);
        try {
            $this->handler->onClose($connection);
        } catch (\Throwable $e) {
            echo 'ws: onClose error fd=' . $fd . ' ' . $e->getMessage() . "\n";
        }
        echo 'ws: close fd=' . $fd . ' total=' . $this->registry->count() . "\n";
    }

    public function count(): int
    {
        return count($this->connections);
    }
}
