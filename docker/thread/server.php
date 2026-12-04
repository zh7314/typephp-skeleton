<?php

declare(strict_types=1);

/**
 * 源码模式 + Swoole 6 线程模式（SWOOLE_THREAD）的最小可运行入口。
 *
 * 用途：验证「不用 AOT 二进制、直接跑 PHP 源码」时，线程模式能不能撑住业务代码。
 * AOT 二进制在 SWOOLE_THREAD 下会 zend_mm_heap corrupted（见 docs §15.4），
 * 所以线程模式只能走「源码 + 常驻 PHP」这条部署形态。
 *
 * 运行：docker compose -f docker/thread/docker-compose.yml up -d
 * 对应容器内命令：php /src/docker/thread/server.php（工作目录 /src）
 */

require __DIR__ . '/../../vendor/autoload.php';

use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Http\SwooleRequestAdapter;
use TypePhpSkeleton\Http\SwooleResponseWriter;
use TypePhpSkeleton\Kernel\RouterHandler;

$port = (int) (getenv('THREAD_PORT') ?: 9602);
$workers = (int) (getenv('TYPEPHP_MASTER_WORKER_NUM') ?: 4);

$server = new Swoole\Http\Server('0.0.0.0', $port, SWOOLE_THREAD);
$server->set([
    'worker_num' => $workers,
    'enable_coroutine' => true,
    'http_compression' => false,
    'log_level' => 3,
]);

$server->on('workerStart', function (Swoole\Http\Server $srv, int $workerId): void {
    // 线程模式下 cwd 是「每线程一份」的（ZTS 的 virtual cwd 不继承主线程），
    // 不 chdir 的话相对路径 public/... 会在每个线程里解析失败 → /api/test/static 404。
    @chdir(__DIR__ . '/../..');

    echo 'src-thread worker id=' . $workerId . ' tid=' . Swoole\Thread::getId() . ' pid=' . getmypid() . ' cwd=' . getcwd() . PHP_EOL;
});

$server->on('request', function (Swoole\Http\Request $req, Swoole\Http\Response $res): void {
    static $handler = null;
    if ($handler === null) {
        $handler = RouterHandler::make();
    }
    $headers = $req->header ?? [];
    $acceptEncoding = (string) ($headers['accept-encoding'] ?? '');
    try {
        $request = SwooleRequestAdapter::adapt($req);
        $response = $handler->handle($request);
    } catch (\Throwable $e) {
        $response = Response::error('internal error: ' . $e->getMessage(), 500);
    }
    SwooleResponseWriter::write($res, $response, $acceptEncoding);
});

echo 'src-thread listening on 0.0.0.0:' . $port . ' workers=' . $workers . PHP_EOL;
$server->start();
