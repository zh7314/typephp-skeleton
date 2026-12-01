<?php

declare(strict_types=1);

namespace Config;

use App\Controller\IndexController;
use App\Controller\Server\StatusController;
use App\Controller\TestController;

/**
 * 路由表（webman config/route.php 的 TypePHP 对应物）。
 *
 * 格式："METHOD /path" => [ControllerClass, MethodName]
 */
final class Route
{
    /** @return array<string, array{class-string, string}> */
    public static function map(): array
    {
        return [
            'GET /' => [IndexController::class, 'index'],
            'GET /doctor' => [IndexController::class, 'doctor'],
            'GET /api/server/status' => [StatusController::class, 'status'],
            'GET /api/server/databases' => [StatusController::class, 'databases'],
            'GET /api/test/random' => [TestController::class, 'random'],
            'GET /api/test/admin' => [TestController::class, 'admin'],
            'GET /api/test/static' => [TestController::class, 'staticFile'],
            'GET /api/test/echo' => [TestController::class, 'echoRequest'],
            'POST /api/test/echo' => [TestController::class, 'echoRequest'],
            'POST /api/test/upload' => [TestController::class, 'upload'],
            'GET /api/test/sleep' => [TestController::class, 'sleep'],
            // A5 验收用：动态路由 + 路径参数注入（`{id:\d+}` 限定数字，`name` 为可选段）
            'GET /api/test/param/{id:\d+}[/{name}]' => [TestController::class, 'param'],
            'GET /api/test/log' => [TestController::class, 'log'],
            'GET /api/test/config' => [TestController::class, 'config'],
        ];
    }

    /**
     * 路由级中间件：键与 `map()` 完全一致，值为中间件类名数组（A5 起由 App 管道消费）。
     *
     * @return array<string, array<int, string>>
     */
    public static function middleware(): array
    {
        return [];
    }
}
