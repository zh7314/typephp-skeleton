<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

use TypePhpSkeleton\Contracts\HttpHandlerInterface;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Http\SwooleRequestAdapter;
use TypePhpSkeleton\Http\SwooleResponseWriter;

/**
 * Swoole 协程 HTTP 监听器（Swoole 类型边界之一）。
 *
 * 职责边界：只做「收请求 → 交给 HttpHandlerInterface → 写回响应」，不认识路由与中间件。
 * SIGTERM/SIGINT：停止 accept → 等在途协程排空（上限 gracefulTimeout）→ 退出。
 */
final class HttpServer
{
    public function __construct(
        private readonly ListenConfig $config,
        private readonly HttpHandlerInterface $handler,
        private readonly bool $compression = true,
    ) {
    }

    public function run(): void
    {
        \Swoole\Coroutine::set([
            'hook_flags' => \SWOOLE_HOOK_ALL,
            'max_coroutine' => $this->config->maxCoroutine,
        ]);
        \Co\run(function (): void {
            $this->serve();
        });
    }

    private function serve(): void
    {
        $server = new \Swoole\Coroutine\Http\Server(
            $this->config->host,
            $this->config->port,
            false,
            $this->config->reusePort,
        );
        $server->set($this->config->toServerSettings());

        $inflight = new InFlight();
        $self = $this;
        $server->handle('/', static function (\Swoole\Http\Request $req, \Swoole\Http\Response $res) use ($self, $inflight): void {
            $self->dispatch($req, $res, $inflight);
        });

        // ⚠️ 信号不可用（见 DrainTrigger 注释）：改由 entrypoint 落标记文件，这里 50ms 轮询接管
        $trigger = new DrainTrigger($this->config->drainFlagFile);
        $trigger->start(static function () use ($self, $server, $inflight): void {
            $self->drain($server, $inflight);
        });
        echo 'serve: drain trigger armed (flag: ' . $this->config->drainFlagFile . ', poll: 50ms)' . "\n";

        echo 'serve: listening on ' . $this->config->address()
            . ' (Swoole 协程 HTTP, pid: ' . getmypid()
            . ', reuse_port: ' . ($this->config->reusePort ? 'on' : 'off')
            . ', max_coroutine: ' . $this->config->maxCoroutine
            . ', max_conn: ' . $this->config->maxConn
            . ', graceful_timeout: ' . $this->config->gracefulTimeout . "s)\n";

        $server->start();
    }

    /** 单个请求的处理：在途计数 → 适配 → 交给 handler → 写出 → 计数归还 */
    public function dispatch(\Swoole\Http\Request $req, \Swoole\Http\Response $res, InFlight $inflight): void
    {
        $inflight->enter();
        try {
            if ($inflight->isDraining()) {
                $response = Response::error('server is shutting down, please retry', 503)
                    ->withHeader('Connection', 'close');
                SwooleResponseWriter::write($res, $response, '');
                return;
            }
            try {
                $request = SwooleRequestAdapter::adapt($req);
                $response = $this->handler->handle($request);
            } catch (\Throwable $e) {
                $response = Response::error('internal error: ' . $e->getMessage(), 500);
            }
            $acceptEncoding = '';
            if ($this->compression) {
                $headers = $req->header ?? [];
                $acceptEncoding = (string) ($headers['accept-encoding'] ?? '');
            }
            SwooleResponseWriter::write($res, $response, $acceptEncoding);
        } finally {
            $inflight->leave();
        }
    }

    /** 优雅停机：先去在途 → 再停在途排空 → 最后关监听（顺序不能反，shutdown 会掐断在途请求） */
    public function drain(\Swoole\Coroutine\Http\Server $server, InFlight $inflight): void
    {
        if ($inflight->isDraining()) {
            return;
        }
        $inflight->beginDrain();
        echo 'shutdown: draining (inflight=' . $inflight->count() . ")\n";
        $drained = $inflight->waitUntilIdle(
            (float) $this->config->gracefulTimeout,
            static function (float $seconds): void {
                \Swoole\Coroutine::sleep($seconds);
            }
        );
        $server->shutdown();
        echo 'shutdown: ' . ($drained ? 'drained' : 'timeout, force exit')
            . ' (inflight=' . $inflight->count() . ")\n";
    }
}
