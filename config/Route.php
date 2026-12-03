<?php

declare(strict_types=1);

namespace Config;

use App\Controller\IndexController;
use App\Controller\TestController;
use TypePhpSkeleton\Route\RouteCollector;

/**
 * 路由表（webman `config/route.php` 的 TypePHP 对应物）。
 *
 * 骨架只保留三个自证接口：
 * - `GET /doctor`        运行时环境（PHP / SAPI / 扩展 / 副本状态）
 * - `GET /api/test/aot`  AOT 语言级探针（同一段代码在 Zend 与 .bin 里语义一致）
 * - `GET /api/test/random` 最小冒烟（随机数 + JSON 出参）
 *
 * 业务路由请放到下游项目（例如 typephp-skeleton-cms）自己的 `Config\Route` 里，
 * 按 `routes(RouteCollector $routes)` 追加即可，不要改这个文件。
 */
final class Route
{
    public static function routes(RouteCollector $routes): void
    {
        $routes->get('/doctor', [IndexController::class, 'doctor']);
        $routes->get('/api/test/aot', [TestController::class, 'aotCompat']);
        $routes->get('/api/test/random', [TestController::class, 'random']);
    }
}
