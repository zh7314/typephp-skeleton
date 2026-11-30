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
        ];
    }
}
