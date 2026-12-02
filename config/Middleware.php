<?php

declare(strict_types=1);

namespace Config;

/**
 * 中间件配置（webman `config/middleware.php` 的 TypePHP 对应物）。
 *
 * 执行顺序：**路由前 → 全局 → 控制器 → 路由 → 方法**，同层按数组顺序，洋葱模型由 `Kernel\MiddlewareChain` 驱动。
 *
 * ⚠️ 只写类名，实例由 `Kernel\MiddlewareResolver` 在进程内缓存（常驻服务下不会每请求 new）。
 *    需要构造参数的中间件，请在构造器里给默认值，或等 A7 容器。
 */
final class Middleware
{
    /**
     * 路由前中间件：在**路由匹配之前**执行，可以短路（连 405/404 也能接管）。
     *
     * 为什么 CORS 必须放这么早：预检请求是 `OPTIONS`，而路由表里没有 OPTIONS 方法，
     * 路由会判 405，`App` 在 405 分支直接返回、根本不进全局中间件链 —— 预检就永远拿不到 204。
     *
     * @return array<int, string>
     */
    public static function preRouting(): array
    {
        return [
            \TypePhpSkeleton\Cors\CorsMiddleware::class,
        ];
    }

    /**
     * 全局中间件：所有命中路由的请求都会经过（404 默认不经过，除非注册了 fallback）。
     *
     * @return array<int, string>
     */
    public static function global(): array
    {
        return [
            \App\Middleware\RequestLogMiddleware::class,
        ];
    }

    /**
     * 控制器级中间件：`控制器类名 => [中间件类名]`。
     *
     * @return array<string, array<int, string>>
     */
    public static function controllers(): array
    {
        return [
            // Z7 前台开放接口：请求日志（对齐 webman 的 ApiLog，写 typephp_cms.request_log）
            // 后台不挂这里：后台走 AdminLogService，两套各记一份会让 MySQL 写入翻倍
            \App\Controller\Open\OpenController::class => [\App\Middleware\ApiLogMiddleware::class],
            // 例：\App\Controller\Server\StatusController::class => [\App\Middleware\AuthMiddleware::class],
        ];
    }

    /**
     * 方法级中间件：`'控制器类名::方法名' => [中间件类名]`。
     *
     * @return array<string, array<int, string>>
     */
    public static function methods(): array
    {
        return [];
    }
}
