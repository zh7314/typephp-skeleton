<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

use TypePhpSkeleton\Contracts\HttpHandlerInterface;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Contracts\TcpHandlerInterface;
use TypePhpSkeleton\Contracts\WebSocketHandlerInterface;
use TypePhpSkeleton\Http\SwooleRequestAdapter;
use TypePhpSkeleton\Http\SwooleResponseWriter;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Connection\RegistryHolder;
use TypePhpSkeleton\Server\Listener\SseListener;
use TypePhpSkeleton\Server\Listener\WebSocketListener;
use TypePhpSkeleton\Server\Relay\SseRelay;
use TypePhpSkeleton\Server\Relay\WsRelay;
use TypePhpSkeleton\Server\Tcp\TcpConfig;
use TypePhpSkeleton\Server\Tcp\TcpListener;
use TypePhpSkeleton\Server\Timer\TimerService;

/**
 * Swoole 协程 HTTP 监听器（Swoole 类型边界之一）。
 *
 * 职责边界：只做「收请求 → 交给 HttpHandlerInterface → 写回响应」，不认识路由与中间件。
 * 同一监听器内按路径可挂 WebSocket 升级（见 WebSocketListener）；长连接不计入 InFlight。
 * SIGTERM/SIGINT：停止 accept → 等在途协程排空（上限 gracefulTimeout）→ 退出。
 *
 * `max_request`（`ListenConfig::$maxRequest`）：处理满 N 个请求后走**同一条优雅停机路径**主动退出，
 * 由 entrypoint 识别 rc=0 补位。用途是把常驻进程的 PHP 堆打回初始水位（碎片、循环引用、
 * 静态缓存都只涨不还），与 php-fpm 的 `pm.max_requests` 同一思路。
 */
final class HttpServer
{
    private ?ConnectionRegistry $registry = null;

    private ?WebSocketListener $webSocket = null;

    private ?SseListener $sse = null;

    private ?TcpListener $tcp = null;

    private ?\Swoole\Coroutine\Http\Server $server = null;

    /** 已处理的普通 HTTP 请求数（WS/SSE 长连接与 drain 期的 503 不计） */
    private int $handled = 0;

    /** 是否已经因 max_request 触发过回收，防止并发协程重复触发 */
    private bool $recycling = false;

    public function __construct(
        private readonly ListenConfig $config,
        private readonly HttpHandlerInterface $handler,
        private readonly bool $compression = true,
        private readonly ?WebSocketHandlerInterface $webSocketHandler = null,
        private readonly string $webSocketPath = '/ws',
        private readonly ?TimerService $timers = null,
        private readonly ?SseConfig $sseConfig = null,
        private readonly ?SseRelay $relay = null,
        private readonly ?TcpConfig $tcpConfig = null,
        private readonly ?TcpHandlerInterface $tcpHandler = null,
        private readonly float $webSocketHeartbeat = 15.0,
        private readonly ?WsRelay $wsRelay = null,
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
        $this->server = $server;

        $inflight = new InFlight();
        $self = $this;

        // 一个进程一份注册表：WS 与 SSE 共用，普通 HTTP 控制器通过 RegistryHolder 拿到它
        $this->registry = new ConnectionRegistry();
        RegistryHolder::set($this->registry, $this->relay);

        if ($this->relay !== null) {
            $relay = $this->relay;
            $registry = $this->registry;
            \Swoole\Coroutine::create(static function () use ($relay, $registry): void {
                $relay->listen($registry);
            });
            echo 'serve: sse relay on channel=' . $relay->channel() . ' origin=' . $relay->origin() . "\n";
        }

        if ($this->wsRelay !== null) {
            RegistryHolder::setWsRelay($this->wsRelay);
            $wsRelay = $this->wsRelay;
            $registry = $this->registry;
            \Swoole\Coroutine::create(static function () use ($wsRelay, $registry): void {
                $wsRelay->listen($registry);
            });
            echo 'serve: ws relay on channel=' . $wsRelay->channel() . ' origin=' . $wsRelay->origin() . "\n";
        }

        if ($this->webSocketHandler !== null) {
            $this->webSocket = new WebSocketListener(
                $this->webSocketPath,
                $this->webSocketHandler,
                $this->registry,
                $this->webSocketHeartbeat,
            );
            echo 'serve: websocket on ' . $this->webSocketPath . ' (same port, heartbeat='
                . $this->webSocketHeartbeat . "s)\n";
        }

        if ($this->sseConfig !== null && $this->sseConfig->isEnabled()) {
            $this->sse = new SseListener(
                $this->sseConfig->path,
                $this->registry,
                $this->sseConfig->channelPrefix,
                $this->sseConfig->heartbeatSeconds,
                $this->sseConfig->queueSize,
            );
            echo 'serve: sse on ' . $this->sseConfig->path . ' (heartbeat='
                . $this->sseConfig->heartbeatSeconds . "s)\n";
        }

        if ($this->tcpConfig !== null && $this->tcpConfig->isEnabled() && $this->tcpHandler !== null) {
            $this->tcp = new TcpListener($this->tcpConfig, $this->tcpHandler);
            $tcp = $this->tcp;
            \Swoole\Coroutine::create(static function () use ($tcp): void {
                $tcp->start();
            });
        }

        $server->handle('/', static function (\Swoole\Http\Request $req, \Swoole\Http\Response $res) use ($self, $inflight): void {
            $self->dispatch($req, $res, $inflight);
        });

        // ⚠️ 信号不可用（见 DrainTrigger 注释）：改由 entrypoint 落标记文件，这里 50ms 轮询接管
        $trigger = new DrainTrigger($this->config->drainFlagFile);
        $trigger->start(static function () use ($self, $server, $inflight): void {
            $self->drain($server, $inflight);
        });
        echo 'serve: drain trigger armed (flag: ' . $this->config->drainFlagFile . ', poll: 50ms)' . "\n";

        if ($this->timers !== null) {
            $this->timers->start();
            echo 'serve: timers started (tasks=' . $this->timers->count() . ', sweep=' . $this->timers->sweepSeconds() . "s)\n";
        }

        echo 'serve: listening on ' . $this->config->address()
            . ' (Swoole 协程 HTTP, pid: ' . getmypid()
            . ', reuse_port: ' . ($this->config->reusePort ? 'on' : 'off')
            . ', max_coroutine: ' . $this->config->maxCoroutine
            . ', max_conn: ' . $this->config->maxConn
            . ', package_max_length: ' . $this->config->packageMaxLength
            . ', buffer_output_size: ' . $this->config->bufferOutputSize
            . ', max_request: ' . ($this->config->maxRequest > 0 ? $this->config->maxRequest : 'off')
            . ', graceful_timeout: ' . $this->config->gracefulTimeout . "s)\n";

        $server->start();
    }

    /** 单个请求的处理：在途计数 → 适配 → 交给 handler → 写出 → 计数归还 */
    public function dispatch(\Swoole\Http\Request $req, \Swoole\Http\Response $res, InFlight $inflight): void
    {
        // WS 升级必须先于业务路由判断：握手后同一个 Response 会被 Swoole 复用为长连接写端
        if ($this->webSocket !== null && $this->webSocket->matches($req)) {
            $this->webSocket->upgrade($req, $res);

            return;
        }

        // SSE 同样是长连接：它的 open() 内部会一直写流，直到连接关闭
        if ($this->sse !== null && $this->sse->matches($req)) {
            $this->sse->open($req, $res);

            return;
        }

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
            $this->afterRequest($inflight);
        }
    }

    /**
     * 请求收尾：计数，到达 `max_request` 就异步走一次优雅停机（回收进程）。
     *
     * 为什么必须**异步**：`drain()` 要等 InFlight 归零，而这里还在请求协程里；
     * 同步调会把「等自己退出」变成死等到 gracefulTimeout。开一个新协程后，
     * 当前请求先正常返回，drain 才看到计数归零。
     */
    private function afterRequest(InFlight $inflight): void
    {
        $this->handled++;
        $max = $this->config->maxRequest;
        if ($max <= 0 || $this->handled < $max || $this->recycling || $this->server === null) {
            return;
        }

        $this->recycling = true;
        $self = $this;
        $server = $this->server;
        echo 'serve: max_request reached (' . $this->handled . '/' . $max . "), recycling gracefully\n";
        \Swoole\Coroutine::create(static function () use ($self, $server, $inflight): void {
            $self->drain($server, $inflight);
            // ⚠️ `shutdown()` 之后 `start()` **不会**自己返回（实测：drain 打印 drained 后进程仍挂着，
            //    只是不再 accept，槽位永远不补位、端口由 docker-proxy 接住，请求全挂）。
            //    所以主动回收必须显式退出；rc=0 由 entrypoint 认成「回收」而不是「崩溃」。
            exit(0);
        });
    }

    /** 优雅停机：先去在途 → 再停在途排空 → 最后关监听（顺序不能反，shutdown 会掐断在途请求） */
    public function drain(\Swoole\Coroutine\Http\Server $server, InFlight $inflight): void
    {
        if ($inflight->isDraining()) {
            return;
        }
        $inflight->beginDrain();
        echo 'shutdown: draining (inflight=' . $inflight->count() . ")\n";
        // 先停定时任务：否则调度协程可能在排空期间继续写响应/日志
        if ($this->timers !== null) {
            $this->timers->stop();
        }
        // 再停中继订阅：不停的话它会一直占着 Redis 连接，且 shutdown 期间还会往关闭中的连接推
        if ($this->relay !== null) {
            $this->relay->stop();
        }
        if ($this->wsRelay !== null) {
            $this->wsRelay->stop();
        }
        // TCP 独立端口：先停 accept 再关在连，连接协程自己退出
        $this->tcp?->stop();
        $drained = $inflight->waitUntilIdle(
            (float) $this->config->gracefulTimeout,
            static function (float $seconds): void {
                \Swoole\Coroutine::sleep($seconds);
            }
        );
        // 长连接不占 inflight，但会拖住 shutdown：先统一关，再停监听
        if ($this->registry !== null) {
            $closed = $this->registry->closeAll();
            if ($closed > 0) {
                echo 'shutdown: long connections closed=' . $closed . "\n";
            }
        }
        $server->shutdown();
        echo 'shutdown: ' . ($drained ? 'drained' : 'timeout, force exit')
            . ' (inflight=' . $inflight->count() . ")\n";
    }
}
