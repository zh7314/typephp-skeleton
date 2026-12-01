<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 洋葱中间件链（webman / Laravel 语义：先入后出，`process()` 里 `$handler($request)` 之前是请求阶段、
 * 之后是响应阶段）。
 *
 * ⚠️ 不用「递归闭包」实现：TypePHP 对闭包捕获与递归的支持有限，这里用可调用对象 `NextHandler`
 *    持有「剩余中间件 + 下标」，一路 `__invoke` 下去，行为等价但完全静态可编译。
 */
final class MiddlewareChain
{
    /**
     * @param array<int, MiddlewareInterface> $middlewares
     * @param callable $core 链尾（真正调控制器的那一步）
     */
    public static function run(array $middlewares, Request $request, callable $core): Response
    {
        if ($middlewares === []) {
            return $core($request);
        }
        if (count($middlewares) === 1) {
            // 只有一层时省掉 NextHandler 分配（全局只有日志中间件是常态）
            return $middlewares[0]->process($request, $core);
        }
        $next = new NextHandler($middlewares, 0, $core);
        return $next($request);
    }
}
