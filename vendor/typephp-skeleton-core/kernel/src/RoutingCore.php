<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 「路由阶段」可调用对象：把 `App::route()` 包成中间件链的末环。
 *
 * 存在的理由：CORS 预检必须在**路由匹配之前**短路。若把 CORS 挂在全局中间件上，
 * OPTIONS 会先被路由判成 405（App 在 405/404 分支直接返回，不走 runRoute），预检拿不到 204。
 * 因此 App 增加「路由前中间件」阶段，它的末环就是这里——指向真正的路由解析+分发。
 */
final class RoutingCore
{
    public function __construct(private readonly App $app)
    {
    }

    public function __invoke(Request $request): Response
    {
        return $this->app->route($request);
    }
}
