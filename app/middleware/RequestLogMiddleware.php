<?php

declare(strict_types=1);

namespace App\Middleware;

use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Kernel\Request;
use TypePhpSkeleton\Kernel\Response;

/**
 * 示例中间件：请求日志。真实认证中间件（cookie 会话 + TOTP）在 M1 实现。
 */
final class RequestLogMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $start = microtime(true);
        $response = $next($request);
        if (\Config\App::DEBUG) {
            error_log(sprintf(
                '[typephp-skeleton] %s %s -> %d (%.1fms)',
                $request->method,
                $request->path,
                $response->status,
                (microtime(true) - $start) * 1000
            ));
        }
        return $response;
    }
}
