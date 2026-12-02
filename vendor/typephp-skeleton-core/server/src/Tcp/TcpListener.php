<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tcp;

use TypePhpSkeleton\Contracts\TcpHandlerInterface;

/**
 * 原生 TCP 监听器（D3）：独立端口，协程 accept，每条连接一个协程。
 *
 * 职责只有三件事：拆帧（`FrameDecoder`）、交给 `TcpHandlerInterface`、按同一协议编码回写。
 * 拆帧失败/超限：回一条 `error: ...`（尽力而为）后断开，避免把坏连接留在那里耗资源。
 */
final class TcpListener
{
    private ?\Swoole\Coroutine\Server $server = null;

    private bool $running = false;

    /** @var array<string, \Swoole\Coroutine\Server\Connection> */
    private array $connections = [];

    public function __construct(
        private readonly TcpConfig $config,
        private readonly TcpHandlerInterface $handler,
    ) {
    }

    public function start(): void
    {
        // 多副本下必须 SO_REUSEPORT：否则第 2 个进程 bind 失败，直接少一半容量（2026-12-02 实测踩到）
        $server = new \Swoole\Coroutine\Server($this->config->host, $this->config->port, false, $this->config->reusePort);
        $server->set(['backlog' => 512]);
        $this->server = $server;
        $this->running = true;

        $handler = $this->handler;
        $config = $this->config;
        $listener = $this;

        $server->handle(static function (\Swoole\Coroutine\Server\Connection $connection) use ($handler, $config, $listener): void {
            $id = bin2hex(random_bytes(6));
            $listener->track($id, $connection);
            echo 'tcp: open id=' . $id . ' total=' . $listener->count() . "\n";

            $decoder = new FrameDecoder($config->protocol, $config->maxFrame);
            try {
                while ($listener->isRunning()) {
                    // 必须阻塞 recv：带 1s 超时时，空闲连接会拿到 false（与对端关闭不可区分），1s 后就被误断
                    $chunk = $connection->recv();
                    // 对端关闭时 Swoole 6.x 这里返回的是 `''` 而不是 false（2026-12-02 实测：
                    // 客户端正常断开后只判 false 会在这个 while 里空转，把一个副本的 CPU 打满）。
                    // TCP 读到 0 字节就是 EOF，两种都按断开处理。
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    foreach ($decoder->feed((string) $chunk) as $frame) {
                        $reply = $handler->handle($frame, $id);
                        if ($reply !== null) {
                            $connection->send($decoder->encode($reply));
                        }
                    }
                }
            } catch (FrameTooLargeException $e) {
                echo 'tcp: frame rejected id=' . $id . ' ' . $e->getMessage() . "\n";
                $connection->send('error: frame too large' . "\n");
            } catch (\Throwable $e) {
                echo 'tcp: error id=' . $id . ' ' . $e->getMessage() . "\n";
            } finally {
                $connection->close();
                $listener->untrack($id);
                echo 'tcp: close id=' . $id . ' total=' . $listener->count() . "\n";
            }
        });

        echo 'serve: tcp on ' . $this->config->host . ':' . $this->config->port
            . ' (protocol=' . $this->config->protocol . ', max_frame=' . $this->config->maxFrame
            . ', reuse_port: ' . ($this->config->reusePort ? 'on' : 'off') . ")\n";

        try {
            $server->start();
        } catch (\Throwable $e) {
            // bind 失败（端口被占）只能让本副本停下来并说清楚，不要静默少一个副本
            echo 'serve: tcp failed to start: ' . $e->getMessage() . "\n";
            $this->running = false;
        }
    }

    /** 停机：停止 accept 并关闭所有在连（连接协程收到 false 自行退出） */
    public function stop(): void
    {
        $this->running = false;
        $closed = count($this->connections);
        echo 'tcp: stop (connections=' . $closed . ")\n";
        try {
            $this->server?->shutdown();
        } catch (\Throwable) {
            // 已经停了
        }
        foreach ($this->connections as $connection) {
            try {
                $connection->close();
            } catch (\Throwable) {
                // 对端已断
            }
        }
        $this->connections = [];
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function count(): int
    {
        return count($this->connections);
    }

    public function track(string $id, \Swoole\Coroutine\Server\Connection $connection): void
    {
        $this->connections[$id] = $connection;
    }

    public function untrack(string $id): void
    {
        unset($this->connections[$id]);
    }
}
