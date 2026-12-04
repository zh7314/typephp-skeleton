<?php

declare(strict_types=1);

namespace App\Server;

use TypePhpSkeleton\Contracts\TcpHandlerInterface;
use TypePhpSkeleton\Server\Tcp\FrameDecoder;
use TypePhpSkeleton\Server\Tcp\FrameTooLargeException;
use TypePhpSkeleton\Server\Tcp\TcpConfig;

/**
 * master/worker 模式下的 TCP 监听器：`Swoole\Http\Server::addListener()` 挂独立端口。
 *
 * 与协程版 `Server\Tcp\TcpListener` 的对应关系：
 * - 协程版每条连接一个协程阻塞 `recv()`；这里走 `on('receive')` 回调，帧由 Swoole 交给 worker；
 * - 拆帧仍是同一套 `FrameDecoder`，但状态必须按 fd 存（一个 worker 同时有多条连接）；
 * - 端口只能在 master 进程 fork 前 addListener，回调在 worker 里执行，`$decoders` 天然进程内隔离。
 */
final class MasterTcpListener
{
    /** @var array<int, FrameDecoder> */
    private array $decoders = [];

    private bool $attached = false;

    public function __construct(
        private readonly \Swoole\Server $server,
        private readonly TcpConfig $config,
        private readonly TcpHandlerInterface $handler,
    ) {
    }

    public function attach(): bool
    {
        $port = $this->server->addListener($this->config->host, $this->config->port, \SWOOLE_SOCK_TCP);
        if ($port === false || $port === null) {
            echo 'serve: tcp listener failed to attach (port=' . $this->config->port . ")\n";

            return false;
        }
        $port->set([
            'backlog' => 512,
            'open_tcp_nodelay' => true,
        ]);
        $self = $this;
        $port->on('receive', function (\Swoole\Server $server, int $fd, int $reactorId, string $data) use ($self): void {
            $self->onReceive($server, $fd, $data);
        });
        $port->on('close', function (\Swoole\Server $server, int $fd, int $reactorId) use ($self): void {
            $self->onClose($fd);
        });
        $this->attached = true;

        return true;
    }

    public function isAttached(): bool
    {
        return $this->attached;
    }

    public function connectionCount(): int
    {
        return count($this->decoders);
    }

    private function onReceive(\Swoole\Server $server, int $fd, string $data): void
    {
        $decoder = $this->decoders[$fd] ?? null;
        if ($decoder === null) {
            $decoder = new FrameDecoder($this->config->protocol, $this->config->maxFrame);
            $this->decoders[$fd] = $decoder;
            echo 'tcp: open fd=' . $fd . ' total=' . $this->connectionCount() . "\n";
        }

        try {
            foreach ($decoder->feed($data) as $frame) {
                $reply = $this->handler->handle($frame, (string) $fd);
                if ($reply !== null) {
                    $server->send($fd, $decoder->encode($reply));
                }
            }
        } catch (FrameTooLargeException $e) {
            echo 'tcp: frame rejected fd=' . $fd . ' ' . $e->getMessage() . "\n";
            try {
                $server->send($fd, "error: frame too large\n");
                $server->close($fd);
            } catch (\Throwable) {
                // 对端已经断了
            }
            unset($this->decoders[$fd]);
        } catch (\Throwable $e) {
            echo 'tcp: error fd=' . $fd . ' ' . $e->getMessage() . "\n";
        }
    }

    private function onClose(int $fd): void
    {
        if (!isset($this->decoders[$fd])) {
            return;
        }
        unset($this->decoders[$fd]);
        echo 'tcp: close fd=' . $fd . ' total=' . $this->connectionCount() . "\n";
    }
}
