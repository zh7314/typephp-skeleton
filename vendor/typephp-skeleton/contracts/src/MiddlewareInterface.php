<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

use TypePhpSkeleton\Kernel\Request;
use TypePhpSkeleton\Kernel\Response;

/**
 * 中间件契约（webman middleware 的 TypePHP 对应物）。
 *
 * handle() 返回 Response 即短路；否则调用 $next 继续。
 */
interface MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response;
}
