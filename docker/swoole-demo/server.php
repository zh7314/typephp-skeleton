<?php

/**
 * Swoole 协程 Demo（M0 spike 基线验证，运行于 phpswoole/swoole 官方镜像容器）。
 *
 * 验证目标：
 *   1. 协程 HTTP 服务器常驻运行（Coroutine\Http\Server，Swoole 6）
 *   2. PDO + SWOOLE_HOOK_ALL：阻塞式 PDO 在协程内自动让出（与 TypePHP 骨架同路径）
 *      注：Swoole 6 已移除旧版 Swoole\Coroutine\MySQL 客户端，统一走 PDO hook
 *   3. 协程并发：10 个协程各执行 SELECT SLEEP(0.5)，总耗时 ≈ 0.5s（串行则 ≈ 5s）
 *
 * 运行：php /app/server.php   （容器内由 compose 启动）
 * 端点：
 *   GET /             欢迎与环境信息
 *   GET /ping         协程 sleep 计时
 *   GET /db           PDO 协程查询（VERSION + 库列表）
 *   GET /concurrent   并发验证（重点：耗时 ~500ms 即协程生效）
 */

declare(strict_types=1);

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

const DB_HOST = 'mysql80';
const DB_PORT = 3306;
const DB_USER = 'root';
const DB_PASS = 'root';

function dbDsn(): string
{
    return sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT);
}

function dbConnect(): PDO
{
    return new PDO(dbDsn(), DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

function jsonResponse(Response $response, array $data, int $status = 200): void
{
    $response->status($status);
    $response->header('Content-Type', 'application/json; charset=utf-8');
    $response->end(json_encode($data, JSON_UNESCAPED_UNICODE));
}

function handleRoot(Request $request, Response $response): void
{
    jsonResponse($response, [
        'app' => 'swoole-coroutine-demo',
        'swoole_version' => SWOOLE_VERSION,
        'php_version' => PHP_VERSION,
        'pdo_hook' => 'SWOOLE_HOOK_ALL',
        'endpoints' => ['/ping', '/db', '/concurrent'],
        'hint' => 'GET /concurrent 应在 ~500ms 返回（10 协程并发 SELECT SLEEP(0.5)）',
    ]);
}

function handlePing(Request $request, Response $response): void
{
    $start = microtime(true);
    Coroutine::sleep(0.1); // 协程挂起，不阻塞 worker
    jsonResponse($response, [
        'pong' => true,
        'sleep_ms' => 100,
        'elapsed_ms' => (int) round((microtime(true) - $start) * 1000),
    ]);
}

function handleDb(Request $request, Response $response): void
{
    try {
        $pdo = dbConnect();
        $version = (string) $pdo->query('SELECT VERSION() AS v')->fetch()['v'];
        $databases = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        $pdo = null;
        jsonResponse($response, [
            'version' => $version,
            'databases' => $databases,
            'client' => 'PDO (SWOOLE_HOOK_ALL)',
        ]);
    } catch (Throwable $e) {
        jsonResponse($response, ['error' => 'mysql failed', 'detail' => $e->getMessage()], 503);
    }
}

function handleConcurrent(Request $request, Response $response): void
{
    try {
        $concurrency = 10;
        $channel = new Coroutine\Channel($concurrency);
        $start = microtime(true);

        // 每个协程独立 PDO 连接，各执行 SELECT SLEEP(0.5)：串行 ~5s，协程并发应 ~0.5s
        for ($i = 0; $i < $concurrency; $i++) {
            Coroutine::create(function () use ($channel): void {
                try {
                    $pdo = dbConnect();
                    $pdo->query('SELECT SLEEP(0.5) AS wait');
                    $pdo = null;
                } catch (Throwable $e) {
                    error_log('[demo] worker failed: ' . $e->getMessage());
                }
                $channel->push(1);
            });
        }
        for ($i = 0; $i < $concurrency; $i++) {
            if ($channel->pop(10.0) === false) {
                throw new RuntimeException('worker timeout');
            }
        }
        $elapsed = (int) round((microtime(true) - $start) * 1000);

        jsonResponse($response, [
            'concurrency' => $concurrency,
            'each_sleep_ms' => 500,
            'elapsed_ms' => $elapsed,
            'sequential_expected_ms' => $concurrency * 500,
            'concurrency_works' => $elapsed < 2000,
        ]);
    } catch (Throwable $e) {
        jsonResponse($response, ['error' => 'concurrent test failed', 'detail' => $e->getMessage()], 503);
    }
}

// ---- 启动（顶层启动代码仅存在于本 demo，非 tpc 编译目标） ----
Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]);

Co\run(function (): void {
    $server = new Server('0.0.0.0', 9501, false);
    $server->handle('/', 'handleRoot');
    $server->handle('/ping', 'handlePing');
    $server->handle('/db', 'handleDb');
    $server->handle('/concurrent', 'handleConcurrent');
    echo "[swoole-coroutine-demo] listening on 0.0.0.0:9501 (swoole " . SWOOLE_VERSION . ", php " . PHP_VERSION . ", PDO hook: ON)\n";
    $server->start();
});
