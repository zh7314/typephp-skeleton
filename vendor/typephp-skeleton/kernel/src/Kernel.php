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

    /** bin 期常驻服务入口（M0 spike 后填充：Swoole 协程或多进程骨架） */
    private static function serve(): void
    {
        self::printBanner();
        echo "serve: 待 M0 spike 确定骨架形态（Swoole 协程 / 多进程）\n";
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
