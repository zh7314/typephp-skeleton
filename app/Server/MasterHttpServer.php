<?php

declare(strict_types=1);

namespace App\Server;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\HttpHandlerInterface;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Http\SwooleRequestAdapter;
use TypePhpSkeleton\Http\SwooleResponseWriter;
use TypePhpSkeleton\Kernel\RouterHandler;
use TypePhpSkeleton\Server\ListenConfig;

/**
 * Swoole 主从（master/worker）HTTP 监听器 —— 路线二原型。
 *
 * 与 `Server\HttpServer`（`Co\run` + `Coroutine\Http\Server`，一个进程一个监听器）的区别：
 * - 本类是 Swoole 原生 `Http\Server`：主进程只负责 accept 与派发，请求由 worker_num 个子进程处理；
 * - 子进程是 fork 出来的，所以 handler（含连接池）必须在 `onWorkerStart` 里建，不能在外层建；
 * - `max_request` 交给 Swoole 原生回收（worker 自己优雅重启，master 补位），不再自己 exit(0)；
 * - 本原型**不含** WS / SSE / TCP / 定时任务 / drain 标记，仅覆盖纯 HTTP 路径，用于性能对比。
 *
 * 开关：`TYPEPHP_SERVER_MODE=master`（默认 coroutine 走原路径），worker 数见 `TYPEPHP_MASTER_WORKER_NUM`。
 */
final class MasterHttpServer
{
    private static ?HttpHandlerInterface $handler = null;

    private static bool $compression = true;

    private static int $workerNum = 4;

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
            // 压缩由 SwooleResponseWriter 在 PHP 侧做（与协程版一致），关掉 Swoole 内置压缩避免双重
            'http_compression' => false,
            'enable_coroutine' => true,
            'log_level' => 3,
        ];
        if ($listen->reusePort) {
            $settings['reuse_port'] = true;
        }
        $server->set($settings);

        // fork 之后每个 worker 各建一份：连接池/静态缓存都不能跨进程共享
        $server->on('workerStart', static function (\Swoole\Http\Server $srv, int $workerId): void {
            self::$handler = RouterHandler::make();
            echo 'serve: worker started id=' . $workerId . ' pid=' . getmypid()
                . ' of ' . self::$workerNum . " (master/worker)\n";
        });

        $server->on('request', static function (\Swoole\Http\Request $req, \Swoole\Http\Response $res): void {
            self::dispatch($req, $res);
        });

        echo 'serve: listening on ' . $listen->address()
            . ' (Swoole master/worker, master pid: ' . getmypid()
            . ', worker_num: ' . $workerNum
            . ', max_request: ' . ($listen->maxRequest > 0 ? $listen->maxRequest : 'off')
            . ', max_coroutine: ' . $listen->maxCoroutine
            . ', reuse_port: ' . ($listen->reusePort ? 'on' : 'off') . ")\n";

        $server->start();
    }

    private static function dispatch(\Swoole\Http\Request $req, \Swoole\Http\Response $res): void
    {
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
