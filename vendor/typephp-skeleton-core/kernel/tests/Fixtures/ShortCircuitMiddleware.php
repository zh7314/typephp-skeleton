<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel\Tests\Fixtures;

use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/** 短路中间件：不调用下一跳，直接返回 403 */
final class ShortCircuitMiddleware implements MiddlewareInterface
{
    public function process(Request $request, callable $handler): Response
    {
        return Response::error('blocked', 403);
    }
}
