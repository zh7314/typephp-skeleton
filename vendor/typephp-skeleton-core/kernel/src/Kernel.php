<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use Support\Autoload;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * HTTP 内核骨架（TypePhpSkeleton 的 Webman support\App 对应物）。
 *
 * 形态说明（对应规划 M0）：
 * - 开发期：普通 PHP CLI，经 php -S 内置服务器进入 handleHttpRequest()；
 * - bin 期：tpc 编译后由 main() 进入 main()，HTTP 骨架按 M0 spike 结果
 *   接入「Swoole 协程常驻服务」或「多进程骨架」二选一（见 README 路线图）。
 */
final class Kernel
{
    public static function main(int $argc, array $argv): void
    {
        $command = $argc > 1 ? $argv[1] : 'help';
        if ($command === 'serve') {
            self::serve();
            return;
        }
        if ($command === 'doctor') {
            self::doctor();
            return;
        }
        if ($command === 'gateway') {
            self::gateway();
            return;
        }
        self::printBanner();
    }

    /** 开发期：php -S 路由回调入口 */
    public static function handleHttpRequest(): void
    {
        $app = App::create();
        $request = Request::fromGlobals();
        $response = $app->handle($request);
        http_response_code($response->status);
        foreach ($response->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        // 文件响应（sendfile 通道）在 php -S 下没有 sendfile，这里退化成 readfile
        if ($response->file !== null) {
            readfile($response->file);
            return;
        }
        echo $response->body;
    }

    /** bin 期常驻服务入口：装配 server 包（监听配置 + 监听器 + 优雅停机），kernel 只提供路由处理器 */
    private static function serve(): void
    {
        if (!extension_loaded('swoole')) {
            echo "serve: 缺少 Swoole 扩展，无法启动常驻服务\n";
            return;
        }
        self::printBanner();

        // 日志缓冲兜底：进程退出（含 docker stop 的正常退出路径）时把剩余日志刷盘。
        // 缓冲上限见 Config\Log::FLUSH_BYTES，被 SIGKILL 时最多丢这么多。
        register_shutdown_function(static function (): void {
            \TypePhpSkeleton\Log\LoggerFactory::flushAll();
        });

        // 配置层告警有地方去：未知配置键会在这里留一条 warning（同进程只告警一次）
        \TypePhpSkeleton\Config\Repository::setLogger(\TypePhpSkeleton\Log\LoggerFactory::make('config'));

        // DB 的 SQL 日志（B2）：database 包只认 LoggerInterface，具体写哪儿由这里决定
        \TypePhpSkeleton\Database\DB::setQueryLogger(
            \TypePhpSkeleton\Database\QueryLogger::fromConfig(\TypePhpSkeleton\Log\LoggerFactory::make('sql'))
        );

        // 进程模型：master/worker（Swoole 自己 fork worker）是默认形态；
        // `TYPEPHP_SERVER_MODE=coroutine` 回到协程版 serve，作为回滚与 A/B 压测开关。
        if (self::serverMode() !== 'coroutine') {
            \App\Server\MasterHttpServer::run();

            return;
        }

        $wsPath = (string) \TypePhpSkeleton\Config\Repository::get('server.websocket_path', '/ws');

        // D4：定时任务宿主。**始终创建**——池维护（空闲收缩）挂在这里，属于框架自身的内存卫生，
        // 不能因为业务关掉了 demo 任务就停掉；`timer.enabled` 现在只决定 App\Timer\DemoTimers 是否注册。
        $timers = new \TypePhpSkeleton\Server\Timer\TimerService(
            (float) \TypePhpSkeleton\Config\Repository::get('timer.sweep_seconds', 0.05),
            null,
            static function (string $name, \Throwable $e): void {
                echo 'timer: task failed name=' . $name . ' ' . $e->getMessage() . "\n";
            },
        );

        // 连接池空闲收缩：每 30s 把空闲超过 max_idle 的连接关回 pool_min。
        // 没有它，一次突发建出来的连接会一直挂到进程重启（4 副本 × 24 = 96 条常驻）。
        $timers->tick('pool.sweep', 30.0, static function (): void {
            $closed = \TypePhpSkeleton\Database\ConnectionPool::sweepAll()
                + \TypePhpSkeleton\Redis\RedisPool::sweepAll();
            if ($closed > 0) {
                echo 'timer: pool sweep closed=' . $closed . "\n";
            }
        });

        if ((bool) \TypePhpSkeleton\Config\Repository::get('timer.enabled', true)) {
            \App\Timer\DemoTimers::boot($timers);
        }

        $sse = null;
        $relay = null;
        $ssePath = (string) \TypePhpSkeleton\Config\Repository::get('sse.path', '/events');
        if ($ssePath !== '') {
            $relayEnabled = (bool) \TypePhpSkeleton\Config\Repository::get('sse.relay_enabled', true);
            $sse = new \TypePhpSkeleton\Server\SseConfig(
                $ssePath,
                (float) \TypePhpSkeleton\Config\Repository::get('sse.heartbeat_seconds', 15.0),
                (int) \TypePhpSkeleton\Config\Repository::get('sse.queue_size', 64),
                (string) \TypePhpSkeleton\Config\Repository::get('sse.channel_prefix', 'sse:'),
                $relayEnabled,
                (string) \TypePhpSkeleton\Config\Repository::get('sse.relay_channel', 'sse:relay'),
            );

            if ($relayEnabled) {
                // origin 用「容器名:pid」：同一容器多副本 pid 不同，跨容器主机名不同
                $relay = new \TypePhpSkeleton\Server\Relay\SseRelay(
                    (string) \TypePhpSkeleton\Config\Repository::get('sse.relay_channel', 'sse:relay'),
                    gethostname() . ':' . getmypid(),
                );
            }
        }

        $listen = \TypePhpSkeleton\Server\ListenConfig::fromConfig();

        // E 剩余项：WS 跨副本中继。与 SSE 同样的 origin 约定（容器名:pid），
        // 保证「自己发的中继消息不会被自己再投一遍」在多副本下成立。
        $wsRelay = null;
        if ($wsPath !== '' && (bool) \TypePhpSkeleton\Config\Repository::get('server.websocket_relay_enabled', true)) {
            $wsRelay = new \TypePhpSkeleton\Server\Relay\WsRelay(
                (string) \TypePhpSkeleton\Config\Repository::get('server.websocket_relay_channel', 'ws:relay'),
                gethostname() . ':' . getmypid(),
            );
        }

        \TypePhpSkeleton\Server\ServerManager::run(
            RouterHandler::make(),
            $listen,
            (bool) \TypePhpSkeleton\Config\Repository::get('server.http_compression', true),
            $wsPath === '' ? null : new \App\WebSocket\EchoHandler(),
            $wsPath,
            $timers,
            $sse,
            $relay,
            \TypePhpSkeleton\Server\Tcp\TcpConfig::fromConfig($listen->reusePort),
            new \App\Tcp\EchoHandler(),
            (float) \TypePhpSkeleton\Config\Repository::get('server.websocket_heartbeat_seconds', 15.0),
            $wsRelay,
        );
    }

    /**
     * 进程模型：`TYPEPHP_SERVER_MODE` 优先，其次 `server.mode`。
     * 只有显式 `coroutine` 走协程版，其它值（含拼错）一律按 master —— 默认形态必须能兜住。
     */
    private static function serverMode(): string
    {
        $mode = getenv('TYPEPHP_SERVER_MODE');
        if ($mode === false || $mode === '') {
            $mode = (string) \TypePhpSkeleton\Config\Repository::get('server.mode', 'master');
        }

        return $mode === 'coroutine' ? 'coroutine' : 'master';
    }

    private static function doctor(): void
    {
        echo 'php: ' . PHP_VERSION . "\n";
        echo 'sapi: ' . php_sapi_name() . "\n";
        echo 'pdo_mysql: ' . (extension_loaded('pdo_mysql') ? 'ok' : 'missing') . "\n";
        echo 'swoole: ' . (extension_loaded('swoole') ? 'ok' : 'missing') . "\n";
    }

    /**
     * 独立 WebSocket 网关入口：与 `serve` 是同一个二进制、不同子命令。
     */
    private static function gateway(): void
    {
        if (!extension_loaded('swoole')) {
            echo "gateway: 缺少 Swoole 扩展，无法启动网关\n";
            return;
        }
        self::printBanner();

        register_shutdown_function(static function (): void {
            \TypePhpSkeleton\Log\LoggerFactory::flushAll();
        });
        \TypePhpSkeleton\Config\Repository::setLogger(\TypePhpSkeleton\Log\LoggerFactory::make('config'));

        \TypePhpSkeleton\Gateway\GatewayServer::run();
    }

    private static function printBanner(): void
    {
        echo "TypePhpSkeleton v0.1.0 (TypePHP AOT)\n";
        echo "commands: serve | gateway | doctor | help\n";
    }
}
