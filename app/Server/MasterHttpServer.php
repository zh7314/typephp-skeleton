<?php

declare(strict_types=1);

namespace App\Server;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\HttpHandlerInterface;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Http\SwooleRequestAdapter;
use TypePhpSkeleton\Http\SwooleResponseWriter;
use TypePhpSkeleton\Kernel\RouterHandler;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Connection\RegistryHolder;
use TypePhpSkeleton\Server\ListenConfig;
use TypePhpSkeleton\Server\Listener\SseListener;
use TypePhpSkeleton\Server\Relay\SseRelay;
use TypePhpSkeleton\Server\Relay\WsRelay;
use TypePhpSkeleton\Server\Tcp\TcpConfig;
use TypePhpSkeleton\Server\Timer\TimerService;
use Support\WorkerStatus;

/**
 * Swoole 原生主从（`Swoole\Http\Server` + `worker_num`）HTTP 服务。
 *
 * 进程模型（默认形态，`TYPEPHP_SERVER_MODE=master`）：
 *   master   只做 accept、信号与 worker 管理（Swoole C 层）
 *   manager  拉起/回收 worker
 *   worker0..N-1  各持一个事件循环 + 协程调度器，业务全部在 worker 内跑
 *
 * 与协程版 `Server\HttpServer`（`Co\run` + `Coroutine\Http\Server`，一进程一监听器）的对应关系：
 * - handler（含 DB/Redis 连接池、Wire 容器）必须在 `onWorkerStart` 里建，**不能**在 fork 前建；
 * - `max_request` 交给 Swoole 原生回收（worker 自己重启，master 补位），不再 `exit(0)`；
 * - SIGTERM 由 Swoole 接管，`max_wait_time` 给在途请求排空时间，不依赖 drain.flag；
 * - 定时器每 worker 一份（连接池收缩），业务定时器只在 worker 0 跑，避免 N 份重复；
 * - 跨 worker 的 WS/SSE 投递仍走 Redis 中继，origin 用「容器名:worker pid」区分。
 *
 * 覆盖通道：HTTP 路由 / 静态文件 / WebSocket / SSE / TCP（`addListener` 独立端口）/ 定时任务。
 * 回滚：`TYPEPHP_SERVER_MODE=coroutine` 回到协程版 `serve`，入口与容器命令都不变。
 */
final class MasterHttpServer
{
    private static ?HttpHandlerInterface $handler = null;

    private static ?ConnectionRegistry $registry = null;

    private static ?MasterWebSocketListener $webSocket = null;

    private static ?SseListener $sse = null;

    private static ?MasterTcpListener $tcp = null;

    private static ?TimerService $timers = null;

    private static ?SseRelay $sseRelay = null;

    private static ?WsRelay $wsRelay = null;

    private static bool $compression = true;

    private static int $workerNum = 1;

    private static string $wsPath = '';

    private static float $wsHeartbeat = 15.0;

    public static function run(): void
    {
        $listen = ListenConfig::fromConfig();
        self::$workerNum = self::resolveWorkerNum();
        self::$compression = (bool) Repository::get('server.http_compression', true);
        self::$wsPath = (string) Repository::get('server.websocket_path', '/ws');
        self::$wsHeartbeat = (float) Repository::get('server.websocket_heartbeat_seconds', 15.0);

        \Swoole\Coroutine::set([
            'hook_flags' => \SWOOLE_HOOK_ALL,
        ]);

        // 开了 WS 就必须用 WebSocket\Server（Http\Server 的子类）：只有它支持
        // `websocket_ping_interval` 做服务端心跳，也只有它会为升级请求自动走 onOpen。
        // 实测：Http\Server + 手写 $response->upgrade() 能收发帧，但 ping 相关设置会被
        // Swoole 判为 unsupported option（docs §16.5）。
        $server = self::$wsPath !== ''
            ? new \Swoole\WebSocket\Server($listen->host, $listen->port)
            : new \Swoole\Http\Server($listen->host, $listen->port);

        $maxWait = max(1, (int) Repository::get('server.master_max_wait_time', 3));
        $settings = [
            'worker_num' => self::$workerNum,
            'max_request' => $listen->maxRequest,
            'max_conn' => $listen->maxConn,
            'backlog' => $listen->backlog,
            'open_tcp_nodelay' => true,
            'package_max_length' => $listen->packageMaxLength,
            'buffer_output_size' => $listen->bufferOutputSize,
            // 压缩由 SwooleResponseWriter 在 PHP 侧做（与协程版一致），关掉内置压缩避免双重
            'http_compression' => false,
            'enable_coroutine' => true,
            'max_coroutine' => $listen->maxCoroutine,
            // SIGTERM / reload 时给在途请求留的排空时间。AOT 下常驻协程不会提前退出，
            // 这个值实际就是停机耗时，取值口径见 Config\Server::MASTER_MAX_WAIT_TIME。
            'max_wait_time' => $maxWait,
            'log_level' => 3,
        ];
        if ($listen->reusePort) {
            $settings['reuse_port'] = true;
        }
        if (self::$wsPath !== '') {
            // 这个 Swoole 构建里没有 websocket_ping_interval/timeout（实测判为 unsupported），
            // 心跳改由 TimerService 自己发 PING 帧 + onMessage 收 PONG（见 MasterWebSocketListener）。
            // 打开 ping/pong 帧回调，协议层的 ping 才会交到 PHP，而不是被 C 层吞掉。
            $settings['open_websocket_ping_frame'] = true;
            $settings['open_websocket_pong_frame'] = true;
        }
        // 派发策略：默认交给 Swoole（HTTP 用固定模式，连接按 fd 绑定 worker）。
        // 连接数不是 worker 数整数倍时容易偏斜，需要更均匀时可设
        // TYPEPHP_MASTER_DISPATCH_MODE=3（抢占/按负载）或 4（IP hash）。
        $dispatchMode = getenv('TYPEPHP_MASTER_DISPATCH_MODE');
        if ($dispatchMode !== false && $dispatchMode !== '' && (int) $dispatchMode >= 1 && (int) $dispatchMode <= 4) {
            $settings['dispatch_mode'] = (int) $dispatchMode;
        }
        $server->set($settings);

        // TCP 是独立端口：必须在 master 进程（fork 之前）addListener，worker 里只处理连接与拆帧
        $tcpConfig = TcpConfig::fromConfig(false);
        if ($tcpConfig->isEnabled()) {
            self::$tcp = new MasterTcpListener($server, $tcpConfig, new \App\Tcp\EchoHandler());
            if (self::$tcp->attach()) {
                echo 'serve: tcp on ' . $tcpConfig->host . ':' . $tcpConfig->port
                    . ' (protocol=' . $tcpConfig->protocol . ', max_frame=' . $tcpConfig->maxFrame
                    . ", master/worker)\n";
            }
        }

        $server->on('workerStart', static function (\Swoole\Http\Server $srv, int $workerId): void {
            self::bootWorker($srv, $workerId);
        });

        $server->on('request', static function (\Swoole\Http\Request $req, \Swoole\Http\Response $res): void {
            self::dispatch($req, $res);
        });

        if (self::$wsPath !== '') {
            // 握手与路径过滤：握手在 C 层完成，onOpen 里只做业务登记与非法路径剔除
            $server->on('open', static function (\Swoole\Http\Server $srv, \Swoole\Http\Request $req): void {
                self::$webSocket?->onOpen($req);
            });
            $server->on('message', static function (\Swoole\Http\Server $srv, \Swoole\WebSocket\Frame $frame): void {
                self::$webSocket?->onMessage($frame);
            });
            // HTTP keep-alive 正常关闭也会走到这里，监听器只认自己登记过的 fd。
            // 参数必须写全 3 个：AOT 编译出的闭包按固定形参校验，少一个就 ArgumentCountError。
            $server->on('close', static function (\Swoole\Http\Server $srv, int $fd, int $reactorId): void {
                self::$webSocket?->onClose($fd);
            });
        }

        // 优雅停机 / reload 时每个 worker 自己收尾：定时器、中继订阅、长连接都不能留到进程外
        $server->on('workerStop', static function (\Swoole\Http\Server $srv, int $workerId): void {
            self::$timers?->stop();
            self::$sseRelay?->stop();
            self::$wsRelay?->stop();
            $closed = self::$registry?->closeAll() ?? 0;
            echo 'shutdown: worker ' . $workerId . ' stopped (long connections closed=' . $closed . ")\n";
        });

        // 停机：SIGTERM 直接由 Swoole master 处理，worker 在 max_wait_time 内排空后退出。
        // AOT 二进制没有可用的信号回调，常驻协程（TimerService / Redis 中继）不会提前退出，
        // 所以实际停机耗时 ≈ max_wait_time（见 Config\Server::MASTER_MAX_WAIT_TIME 与文档 §16.6）。

        echo 'serve: listening on ' . $listen->address()
            . ' (Swoole master/worker, master pid: ' . getmypid()
            . ', worker_num: ' . self::$workerNum
            . ', max_request: ' . ($listen->maxRequest > 0 ? $listen->maxRequest : 'off')
            . ', max_coroutine: ' . $listen->maxCoroutine
            . ', max_wait_time: ' . $maxWait . 's'
            . ', reuse_port: ' . ($listen->reusePort ? 'on' : 'off')
            . ', ws: ' . (self::$wsPath === '' ? 'off' : self::$wsPath)
            . ", sse: " . ((string) Repository::get('sse.path', '/events') ?: 'off') . ")\n";

        $server->start();
    }

    /**
     * worker 数：`TYPEPHP_MASTER_WORKER_NUM` 显式值优先，否则 auto = min(核数, `TYPEPHP_SERVER_WORKERS_MAX`)。
     *
     * 纯函数口径（可单测）：显式数字 > 0 直接用；auto/非法值按核数与上限取小，下限 1。
     */
    public static function resolveWorkerNum(?string $raw = null, ?int $cores = null, ?int $cap = null): int
    {
        $raw ??= self::envString('TYPEPHP_MASTER_WORKER_NUM', 'auto');
        $cap ??= self::envInt('TYPEPHP_SERVER_WORKERS_MAX', 4);
        $cores ??= self::cpuCores();
        if ($cap < 1) {
            $cap = 1;
        }
        if ($raw !== '' && preg_match('/^\d+$/', $raw) === 1 && (int) $raw > 0) {
            return (int) $raw;
        }

        return max(1, min($cores > 0 ? $cores : 1, $cap));
    }

    /** 当前机器可用核数（容器里看的是 CPU 亲和性，不认 --cpus 配额） */
    public static function cpuCores(): int
    {
        if (function_exists('swoole_cpu_num')) {
            $cores = (int) swoole_cpu_num();
            if ($cores > 0) {
                return $cores;
            }
        }
        // 直接跑二进制（不经过 entrypoint）时的兜底；容器里 entrypoint 已经把 auto 算成数字了
        $info = @file_get_contents('/proc/cpuinfo');
        if ($info !== false && $info !== '') {
            $count = preg_match_all('/^processor\s*:/m', $info);
            if ($count !== false && $count > 0) {
                return $count;
            }
        }

        return 1;
    }

    private static function bootWorker(\Swoole\Http\Server $server, int $workerId): void
    {
        // fork 之后每个 worker 各建一份：handler、连接池、注册表、中继订阅都不能跨进程共享
        self::$handler = RouterHandler::make();
        self::$registry = new ConnectionRegistry();
        RegistryHolder::set(self::$registry);

        self::bootRelays();

        $ssePath = (string) Repository::get('sse.path', '/events');
        if ($ssePath !== '') {
            self::$sse = new SseListener(
                $ssePath,
                self::$registry,
                (string) Repository::get('sse.channel_prefix', 'sse:'),
                (float) Repository::get('sse.heartbeat_seconds', 15.0),
                (int) Repository::get('sse.queue_size', 64),
            );
        }

        if (self::$wsPath !== '') {
            self::$webSocket = new MasterWebSocketListener(
                $server,
                self::$wsPath,
                new \App\WebSocket\EchoHandler(),
                self::$registry,
            );
        }

        self::$timers = self::startTimers($workerId);
        if ($workerId === 0) {
            self::writeStatus();
        }

        echo 'serve: worker started id=' . $workerId . ' pid=' . getmypid()
            . ' of ' . self::$workerNum
            . ' (master/worker, timers=' . self::$timers->count()
            . ', ws=' . (self::$wsPath === '' ? 'off' : 'on') . ")\n";
    }

    /** 中继订阅必须每 worker 一份：origin 带各自 pid，消息才不会在 worker 之间被去重掉 */
    private static function bootRelays(): void
    {
        $origin = gethostname() . ':' . getmypid();

        $ssePath = (string) Repository::get('sse.path', '/events');
        if ($ssePath !== '' && (bool) Repository::get('sse.relay_enabled', true)) {
            self::$sseRelay = new SseRelay(
                (string) Repository::get('sse.relay_channel', 'sse:relay'),
                $origin,
            );
            RegistryHolder::set(self::$registry, self::$sseRelay);
            $relay = self::$sseRelay;
            $registry = self::$registry;
            \Swoole\Coroutine::create(static function () use ($relay, $registry): void {
                $relay->listen($registry);
            });
            echo 'serve: sse relay on channel=' . $relay->channel() . ' origin=' . $origin . "\n";
        }

        if (self::$wsPath !== '' && (bool) Repository::get('server.websocket_relay_enabled', true)) {
            self::$wsRelay = new WsRelay(
                (string) Repository::get('server.websocket_relay_channel', 'ws:relay'),
                $origin,
            );
            RegistryHolder::setWsRelay(self::$wsRelay);
            $relay = self::$wsRelay;
            $registry = self::$registry;
            \Swoole\Coroutine::create(static function () use ($relay, $registry): void {
                $relay->listen($registry);
            });
            echo 'serve: ws relay on channel=' . $relay->channel() . ' origin=' . $origin . "\n";
        }
    }

    /**
     * 定时任务：连接池空闲收缩每 worker 都要跑（池是每进程一份）；
     * 业务定时器（DemoTimers 这类）与运行状态落盘只在 worker 0 跑，避免 N 份重复执行。
     */
    private static function startTimers(int $workerId): TimerService
    {
        $timers = new TimerService(
            (float) Repository::get('timer.sweep_seconds', 0.05),
            null,
            static function (string $name, \Throwable $e): void {
                echo 'timer: task failed name=' . $name . ' ' . $e->getMessage() . "\n";
            },
        );

        $timers->tick('pool.sweep', 30.0, static function (): void {
            $closed = \TypePhpSkeleton\Database\ConnectionPool::sweepAll()
                + \TypePhpSkeleton\Redis\RedisPool::sweepAll();
            if ($closed > 0) {
                echo 'timer: pool sweep closed=' . $closed . "\n";
            }
        });

        if ($workerId === 0) {
            if ((bool) Repository::get('timer.enabled', true)) {
                \App\Timer\DemoTimers::boot($timers);
            }
            // /doctor 的 workers 字段：master 模式没有 entrypoint supervisor，由 worker 0 落盘
            $timers->tick('master.status', 5.0, static function (): void {
                self::writeStatus();
            });
        }

        // WS 心跳：每个 worker 只管自己的连接，间隔取超时的一半，保证最迟一个超时周期内探到断连
        if (self::$wsPath !== '') {
            $timers->tick('ws.heartbeat', max(5.0, self::$wsHeartbeat / 2), static function (): void {
                self::$webSocket?->heartbeat(self::$wsHeartbeat);
            });
        }

        $timers->start();

        return $timers;
    }

    private static function writeStatus(): void
    {
        WorkerStatus::write(
            self::$workerNum,
            self::$workerNum,
            0,
            0,
            'master',
        );
    }

    private static function dispatch(\Swoole\Http\Request $req, \Swoole\Http\Response $res): void
    {
        // WS 升级请求由 Swoole\WebSocket\Server 在 C 层握手，不会进到 onRequest；
        // 这里只剩 SSE 与普通 HTTP 两条路径。
        if (self::$sse !== null && self::$sse->matches($req)) {
            self::$sse->open($req, $res);

            return;
        }

        $handler = self::$handler;
        if ($handler === null) {
            $handler = RouterHandler::make();
            self::$handler = $handler;
        }

        $acceptEncoding = '';
        if (self::$compression) {
            $headers = $req->header ?? [];
            $acceptEncoding = (string) ($headers['accept-encoding'] ?? '');
        }

        try {
            $request = SwooleRequestAdapter::adapt($req);
            $response = $handler->handle($request);
        } catch (\Throwable $e) {
            $response = Response::error('internal error: ' . $e->getMessage(), 500);
        }

        SwooleResponseWriter::write($res, $response, $acceptEncoding);
    }

    private static function envString(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }

    private static function envInt(string $name, int $default): int
    {
        $value = self::envString($name, (string) $default);

        return preg_match('/^\d+$/', $value) === 1 && (int) $value > 0 ? (int) $value : $default;
    }
}
