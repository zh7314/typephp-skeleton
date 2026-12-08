<?php

declare(strict_types=1);

namespace App\Generated;

/**
 * 由 `php tools/wire/generate.php` 生成，请勿手改。
 *
 * 控制器依赖在这里按拓扑序显式构造：没有容器、没有工厂表、没有反射。
 * 依赖写错（缺失或成环）会在生成阶段报错，而不是等到某个请求才 500。
 * 输入：App\Wire\Providers（provider）+ Config\Route（路由表）
 * 规模：4 个控制器，2 个 provider。
 */
final class Wire
{
    /**
     * 进程级控制器表：`类名 => 实例`，每个 worker 构造一次，请求期只读。
     *
     * @return array<string, object>
     */
    public static function controllers(): array
    {
        $indexController = new \App\Controller\IndexController();
        $adminRepository = \App\Wire\Providers::adminRepository();
        $testController = \App\Wire\Providers::testController($adminRepository);
        $socketController = new \App\Controller\SocketController();
        $socketInternalController = new \App\Controller\SocketInternalController();

        return [
            \App\Controller\IndexController::class => $indexController,
            \App\Controller\TestController::class => $testController,
            \App\Controller\SocketController::class => $socketController,
            \App\Controller\SocketInternalController::class => $socketInternalController,
        ];
    }
}
