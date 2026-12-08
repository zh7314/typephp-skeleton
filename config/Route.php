<?php

declare(strict_types=1);

namespace Config;

use App\Controller\IndexController;
use App\Controller\SocketController;
use App\Controller\SocketInternalController;
use App\Controller\TestController;
use TypePhpSkeleton\InternalApi\InternalTokenMiddleware;
use TypePhpSkeleton\Route\RouteCollector;

/**
 * 路由表（webman `config/route.php` 的 TypePHP 对应物）。
 *
 * 骨架只保留一个健康检查 + 测试接口 + socket 两条最小链路：
 * - `GET /doctor`           运行时环境（PHP / SAPI / 扩展 / worker 状态）
 * - `GET /api/test/random`  纯计算链路
 * - `GET /api/test/admin`   数据链路（typephp_test.admin 随机一条）
 * - `GET /api/test/static`  静态文件链路（public/test/demo.html）
 * - `POST /api/socket/ticket`        签发一次性 WS 连接票据（demo）
 * - `POST /internal/socket/command`  gateway 内部回调（内部令牌保护）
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

        // socket 鉴权票据（demo：直接按 uid 签发，真实项目替换成自己的登录态）
        $routes->post('/api/socket/ticket', [SocketController::class, 'ticket']);

        // gateway 内部回调：只允许带内部令牌的请求进入
        $routes->add(
            ['POST'],
            '/internal/socket/command',
            [SocketInternalController::class, 'command'],
            ['middleware' => [InternalTokenMiddleware::class]],
        );

        // 网关节点/指标汇总（内部令牌保护）
        $routes->add(
            ['GET'],
            '/internal/socket/metrics',
            [SocketInternalController::class, 'metrics'],
            ['middleware' => [InternalTokenMiddleware::class]],
        );
    }
}
