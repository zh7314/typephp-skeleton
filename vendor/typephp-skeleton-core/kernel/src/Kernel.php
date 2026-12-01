<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use Support\Autoload;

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
        self::printBanner();
    }

    /** 开发期：php -S 路由回调入口 */
    public static function handleHttpRequest(): void
    {
        $router = Router::make();
        $request = Request::fromGlobals();
        $response = $router->dispatch($request);
        http_response_code($response->status);
        foreach ($response->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $response->body;
    }

    /** bin 期常驻服务入口：Swoole 协程 HTTP 服务器（M0 spike 验证通过形态） */
    private static function serve(): void
    {
        if (!extension_loaded('swoole')) {
            echo "serve: 缺少 Swoole 扩展，无法启动常驻服务\n";
            return;
        }
        \Swoole\Coroutine::set(['hook_flags' => \SWOOLE_HOOK_ALL]);
        self::printBanner();
        $listen = \Config\Server::LISTEN_HOST . ':' . \Config\Server::LISTEN_PORT;
        echo "serve: listening on {$listen} (Swoole 协程 HTTP, PDO hook: SWOOLE_HOOK_ALL)\n";
        \Co\run(static function (): void {
            $server = new \Swoole\Coroutine\Http\Server(
                \Config\Server::LISTEN_HOST,
                \Config\Server::LISTEN_PORT,
                false
            );
            $server->handle('/', static function (\Swoole\Http\Request $req, \Swoole\Http\Response $res): void {
                self::handleRequest($req, $res);
            });
            $server->start();
        });
    }

    /** Swoole 请求 → 框架 Request → Router 分派 → 框架 Response → Swoole 响应 */
    private static function handleRequest(\Swoole\Http\Request $req, \Swoole\Http\Response $res): void
    {
        try {
            $request = new Request(
                method: (string) ($req->server['request_method'] ?? 'GET'),
                path: (string) ($req->server['path_info'] ?? parse_url((string) ($req->server['request_uri'] ?? '/'), \PHP_URL_PATH)),
                query: self::stringify($req->get ?? []),
                post: self::stringify($req->post ?? []),
            );
            $response = Router::make()->dispatch($request);
        } catch (\Throwable $e) {
            $response = Response::error('internal error: ' . $e->getMessage(), 500);
        }
        $res->status($response->status);
        foreach ($response->headers as $name => $value) {
            $res->header($name, $value);
        }
        $res->end($response->body);
    }

    /**
     * 查询/表单参数统一转 string map（协程回调内的强类型边界处理）。
     *
     * @param array<string, mixed> $raw
     * @return array<string, string>
     */
    private static function stringify(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            $out[(string) $key] = is_scalar($value) ? (string) $value : '';
        }
        return $out;
    }

    private static function doctor(): void
    {
        echo 'php: ' . PHP_VERSION . "\n";
        echo 'sapi: ' . php_sapi_name() . "\n";
        echo 'pdo_mysql: ' . (extension_loaded('pdo_mysql') ? 'ok' : 'missing') . "\n";
        echo 'swoole: ' . (extension_loaded('swoole') ? 'ok' : 'missing') . "\n";
    }

    private static function printBanner(): void
    {
        echo "TypePhpSkeleton v0.1.0 (TypePHP AOT)\n";
        echo "commands: serve | doctor | help\n";
    }
}
