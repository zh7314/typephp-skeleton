<?php

declare(strict_types=1);

namespace Config;

use App\Controller\IndexController;
use App\Controller\TestController;
use TypePhpSkeleton\Route\RouteCollector;

/**
 * 路由表（webman `config/route.php` 的 TypePHP 对应物）。
 *
 * 骨架只保留一个健康检查 + 三个测试接口：
 * - `GET /doctor`           运行时环境（PHP / SAPI / 扩展 / 副本状态）；`?aot=1` 附带 AOT 探针结果
 * - `GET /api/test/random`  纯计算链路
 * - `GET /api/test/admin`   数据链路（typephp_test.admin 随机一条）
 * - `GET /api/test/static`  静态文件链路（public/test/demo.html）
 *
 * 业务路由请放到下游项目（例如 typephp-skeleton-cms）自己的 `Config\Route` 里，
 * 按 `routes(RouteCollector $routes)` 追加即可，不要改这个文件。
 */
final class Route
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/doctor', [IndexController::class, 'doctor']);

        $routes->get('/api/test/random', [TestController::class, 'random']);
        $routes->get('/api/test/admin', [TestController::class, 'admin']);
        $routes->get('/api/test/static', [TestController::class, 'staticFile']);
    }
}
