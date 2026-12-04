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
 * Swoole 6 线程模式（`SWOOLE_THREAD`）HTTP 监听器 —— 「每核一线程 + epoll」试验。
 *
 * 与 MasterHttpServer（`SWOOLE_PROCESS`，每核一进程）的唯一区别是第三个构造参数：
 * Event Worker 从进程变成线程，全部活在同一进程空间里，epoll/事件循环仍是每单元一份。
 *
 * 前提：PHP 必须是 ZTS，且 swoole 扩展编译时带 `--enable-swoole-thread`（否则 SWOOLE_THREAD 常量不存在）。
 * 开关：`TYPEPHP_SERVER_MODE=thread`，线程数见 `TYPEPHP_MASTER_WORKER_NUM`。
 *
 * ⚠️ 实测结论（2026-12-04）：**AOT 产物跑不通**。同一镜像里用纯 PHP 脚本起 `SWOOLE_THREAD`
 * 完全正常（4 个 worker 线程、同 pid 不同 tid、请求正常），但换成 tpc 编译出的二进制后，
 * 打印完 listening 就 `zend_mm_heap corrupted`（SIGSEGV 139），给了 `bootstrap` 引导脚本也一样，
 * 崩点在 worker 线程建立自己的 Zend 上下文时，`onWorkerStart` 都还没执行。
 * 原因：线程 worker 会在同一进程里为每个线程新建 VM，再回调主线注册的、指向已编译 C 代码和主堆对象的闭包；
 * AOT 输出假设只有一个 Zend 堆（embed SAPI 在主线程初始化），跨线程访问直接踩堆。
 * 保留本类只为留证与将来 tpc 支持 TSRM 后复测用，生产不要开 `TYPEPHP_SERVER_MODE=thread`。
 */
final class ThreadHttpServer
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

        $server = new \Swoole\Http\Server($listen->host, $listen->port, \SWOOLE_THREAD);

        $settings = [
            'worker_num' => $workerNum,
            'max_request' => $listen->maxRequest,
            'max_conn' => $listen->maxConn,
            'backlog' => $listen->backlog,
            'open_tcp_nodelay' => true,
            'package_max_length' => $listen->packageMaxLength,
            'buffer_output_size' => $listen->bufferOutputSize,
            'http_compression' => false,
            'enable_coroutine' => true,
            'log_level' => 3,
        ];

        // 线程模式下 worker 线程需要一段「引导脚本」才能建立自己的 PHP 执行上下文。
        // AOT 产物没有源码文件，这里允许用环境变量指一个空引导文件（存在才塞进去），
        // 用于观察「没有引导脚本」时会退化成什么行为。
        $bootstrap = getenv('TYPEPHP_THREAD_BOOTSTRAP');
        if ($bootstrap !== false && $bootstrap !== '') {
            $settings['bootstrap'] = $bootstrap;
        }

        $server->set($settings);

        $server->on('workerStart', static function (\Swoole\Http\Server $srv, int $workerId): void {
            self::$handler = RouterHandler::make();
            echo 'serve: thread worker started id=' . $workerId . ' tid=' . (\Swoole\Thread::getId())
                . ' of ' . self::$workerNum . " (SWOOLE_THREAD, pid=" . getmypid() . ")\n";
        });

        $server->on('request', static function (\Swoole\Http\Request $req, \Swoole\Http\Response $res): void {
            self::dispatch($req, $res);
        });

        echo 'serve: listening on ' . $listen->address()
            . ' (Swoole SWOOLE_THREAD, pid: ' . getmypid()
            . ', worker(thread)_num: ' . $workerNum
            . ', max_request: ' . ($listen->maxRequest > 0 ? $listen->maxRequest : 'off')
            . ', bootstrap: ' . ($bootstrap === false || $bootstrap === '' ? 'none' : $bootstrap) . ")\n";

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
