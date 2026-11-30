<?php

/**
 * Spike-B：AOT 编译的 Swoole 协程 HTTP 服务器（对应官方 examples/swoole/http.php，
 * 增加协程并发验证端点）。
 *
 * 编译：tpc swoole_http.php -O2 -o swoole_http
 * 运行：./swoole_http serve
 * 验证：curl http://127.0.0.1:9502/         → 环境 + 协程信息
 *       curl http://127.0.0.1:9502/parallel → 10 协程 Co::sleep(0.5)，应 ~500ms
 */

use Swoole\Coroutine;

function parallelSleeps(int $count, float $seconds): float
{
    $begin = microtime(true);
    $wg = new Swoole\Coroutine\WaitGroup();
    for ($i = 0; $i < $count; $i++) {
        $wg->add();
        Coroutine::create(static function () use ($wg, $seconds): void {
            Coroutine::sleep($seconds); // 协程让出，穿越 AOT native 栈帧
            $wg->done();
        });
    }
    $wg->wait();
    return microtime(true) - $begin;
}

function main(int $argc, array $argv): void
{
    $http = new Swoole\Http\Server('0.0.0.0', 9502);
    $http->set(['worker_num' => 1, 'hook_flags' => SWOOLE_HOOK_ALL]);

    $http->on('request', function (Swoole\Http\Request $request, Swoole\Http\Response $response): void {
        $path = $request->server['path_info'] ?? '/';
        if ($path === '/parallel') {
            $elapsed = parallelSleeps(10, 0.5);
            $body = json_encode([
                'concurrency' => 10,
                'each_sleep_ms' => 500,
                'elapsed_ms' => (int) round($elapsed * 1000),
                'concurrency_works' => $elapsed < 2.0,
                'runtime' => 'TypePHP AOT + Swoole',
            ], JSON_UNESCAPED_UNICODE);
            $response->header('Content-Type', 'application/json; charset=utf-8');
            $response->end($body);
            return;
        }
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $response->end(json_encode([
            'app' => 'aot-spike-swoole',
            'swoole' => SWOOLE_VERSION,
            'php' => PHP_VERSION,
            'endpoints' => ['/parallel'],
        ], JSON_UNESCAPED_UNICODE));
    });

    echo "[aot-spike] AOT binary + Swoole listening on 0.0.0.0:9502 (swoole " . SWOOLE_VERSION . ", php " . PHP_VERSION . ")\n";
    $http->start();
}
