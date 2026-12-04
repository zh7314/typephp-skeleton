<?php

declare(strict_types=1);

namespace App\Server;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\HttpHandlerInterface;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Http\SwooleRequestAdapter;
use TypePhpSkeleton\Http\SwooleResponseWriter;
use TypePhpSkeleton\Kernel\RouterHandler;
use TypePhpSkeleton\Log\LoggerFactory;
use TypePhpSkeleton\Server\ListenConfig;
use TypePhpSkeleton\Server\Timer\TimerService;

/**
 * Swoole 原生主从（`Swoole\Http\Server` + `worker_num`）HTTP 监听器。
 *
 * 与 `Server\HttpServer`（`Co\run` + `Coroutine\Http\Server`，一进程一监听器）的区别：
 * - 主进程只负责 accept 与派发，请求由 worker_num 个子进程处理，每个 worker 一个事件循环；
 * - 子进程是 fork 出来的，所以 handler（含 DB/Redis 连接池）必须在 `onWorkerStart` 里建；
 * - `max_request` 交给 Swoole 原生回收（worker 自己优雅重启，master 补位），不再自己 exit(0)；
 * - SIGTERM 由 Swoole 的 C 层处理，配合 `max_wait_time` 等在途请求结束，不依赖 shell 的排水标记。
 *
 * 覆盖范围：纯 HTTP 路由、静态文件、定时任务（池收缩每 worker 一份、业务任务只在 worker 0）。
 * **不含** WebSocket / SSE / TCP —— 这三条长连接通道仍由协程版 `serve` 提供，
 * master 模式下对应路径会明确回 501，而不是静默 404。
 *
 * 开关：`TYPEPHP_SERVER_MODE=master`；worker 数 `TYPEPHP_MASTER_WORKER_NUM`（默认 4）。
 */
final class MasterHttpServer
{
    private static ?HttpHandlerInterface $handler = null;

    private static bool $compression = true;

    private static int $workerNum = 4;

    /** master 模式下没有实现的通道，请求命中时回 501 并说明原因 */
    private static string $wsPath = '';

    private static string $ssePath = '';

    public static function run(): void
    {
        $listen = ListenConfig::fromConfig();
        $envWorkers = getenv('TYPEPHP_MASTER_WORKER_NUM');
        $workerNum = $envWorkers !== false && $envWorkers !== '' ? (int) $envWorkers : 4;
        if ($workerNum < 1) {
            $workerNum = 1;
        }
        self::$workerNum = $workerNum;
        self::$compression = (bool) Repository::get('server.http_compression', true);
        self::$wsPath = (string) Repository::get('server.websocket_path', '/ws');
        self::$ssePath = (string) Repository::get('sse.path', '/events');

        // 与协程版 serve 对齐的进程级兜底：日志缓冲在进程退出时刷盘
        register_shutdown_function(static function (): void {
            LoggerFactory::flushAll();
        });
        Repository::setLogger(LoggerFactory::make('config'));
        \TypePhpSkeleton\Database\DB::setQueryLogger(
            \TypePhpSkeleton\Database\QueryLogger::fromConfig(LoggerFactory::make('sql'))
        );

        \Swoole\Coroutine::set([
            'hook_flags' => \SWOOLE_HOOK_ALL,
            'max_coroutine' => $listen->maxCoroutine,
        ]);

        $server = new \Swoole\Http\Server($listen->host, $listen->port);
        $settings = [
            'worker_num' => $workerNum,
            'max_request' => $listen->maxRequest,
            'max_conn' => $listen->maxConn,
            'backlog' => $listen->backlog,
            'open_tcp_nodelay' => true,
            'package_max_length' => $listen->packageMaxLength,
            'buffer_output_size' => $listen->bufferOutputSize,
            // 压缩由 SwooleResponseWriter 在 PHP 侧做（与协程版一致），关掉内置压缩避免双重
            'http_compression' => false,
            'enable_coroutine' => true,
            // SIGTERM / reload 时给在途请求留的排空时间，替代协程版的 drain.flag + InFlight
            'max_wait_time' => $listen->gracefulTimeout,
            'log_level' => 3,
        ];
        if ($listen->reusePort) {
            $settings['reuse_port'] = true;
        }
        // 派发策略：默认交给 Swoole（HTTP 用 2 固定模式：连接按 fd 绑定 worker）。
        // 连接数不是 worker 数整数倍时容易偏斜（实测出现过某个 worker 完全空闲），
        // 需要更均匀时可以设 TYPEPHP_MASTER_DISPATCH_MODE=3（抢占/按负载）或 4（IP hash）。
        $dispatchMode = getenv('TYPEPHP_MASTER_DISPATCH_MODE');
        if ($dispatchMode !== false && $dispatchMode !== '' && (int) $dispatchMode >= 1 && (int) $dispatchMode <= 4) {
            $settings['dispatch_mode'] = (int) $dispatchMode;
        }
        $server->set($settings);

        // fork 之后每个 worker 各建一份：连接池、定时器、静态缓存都不能跨进程共享
        $server->on('workerStart', static function (\Swoole\Http\Server $srv, int $workerId): void {
            self::$handler = RouterHandler::make();
            $timers = self::startTimers($workerId);
            echo 'serve: worker started id=' . $workerId . ' pid=' . getmypid()
                . ' of ' . self::$workerNum
                . ' (master/worker, timers=' . $timers->count() . ")\n";
        });

        $server->on('request', static function (\Swoole\Http\Request $req, \Swoole\Http\Response $res): void {
            self::dispatch($req, $res);
        });

        echo 'serve: listening on ' . $listen->address()
            . ' (Swoole master/worker, master pid: ' . getmypid()
            . ', worker_num: ' . $workerNum
            . ', max_request: ' . ($listen->maxRequest > 0 ? $listen->maxRequest : 'off')
            . ', max_coroutine: ' . $listen->maxCoroutine
            . ', max_wait_time: ' . $listen->gracefulTimeout . "s"
            . ', reuse_port: ' . ($listen->reusePort ? 'on' : 'off')
            . ")\n";
        if (self::$wsPath !== '' || self::$ssePath !== '') {
            echo 'serve: 注意 —— master/worker 模式未实现长连接通道（'
                . self::$wsPath . ' / ' . self::$ssePath . "），命中将回 501；需要 WS/SSE 请用协程版 serve\n";
        }

        $server->start();
    }

    /**
     * 定时任务：连接池空闲收缩每 worker 都要跑（池是每进程一份）；
     * 业务定时器（DemoTimers / prune 这类）只让 worker 0 跑，避免 N 份重复执行。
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

        if ($workerId === 0 && (bool) Repository::get('timer.enabled', true)) {
            \App\Timer\DemoTimers::boot($timers);
        }

        $timers->start();

        return $timers;
    }

    private static function dispatch(\Swoole\Http\Request $req, \Swoole\Http\Response $res): void
    {
        // 长连接通道未实现：明确 501，别让客户端以为是自己请求错了
        $uri = (string) ($req->server['request_uri'] ?? '');
        $pathOnly = $uri === '' ? '' : (string) strtok($uri, '?');
        if ((self::$wsPath !== '' && $pathOnly === self::$wsPath)
            || (self::$ssePath !== '' && $pathOnly === self::$ssePath)) {
            $res->status(501);
            $res->header('content-type', 'application/json; charset=utf-8');
            $res->end('{"code":501,"message":"long-lived channels (ws/sse) are not available in master/worker mode, use coroutine serve"}');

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
}
