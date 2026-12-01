<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 中间件契约（webman middleware 的 TypePHP 对应物）。
 *
 * process() 返回 Response 即短路；否则调用 $handler($request) 继续。
 * 执行顺序由 kernel 统一驱动：全局 → 应用 → 控制器 → 路由 → 方法。
 */
interface MiddlewareInterface
{
    public function process(Request $request, callable $handler): Response;
}
