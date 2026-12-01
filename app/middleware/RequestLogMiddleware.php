<?php

declare(strict_types=1);

namespace App\Middleware;

use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Log\Logger;
use TypePhpSkeleton\Log\LoggerFactory;

/**
 * 示例中间件：HTTP 访问日志（真实认证中间件在 M1 实现）。
 *
 * ⚠️ 不要在这里用 `error_log()`：它是每请求一次的 stderr 系统调用，A5 实测把
 *    random c=100 从 88.5k 压到 33.3k。日志走 A6 的 `Logger`，内部按 8KB 攒批落盘；
 *    完全不想记访问日志时把 `Config\Log::HTTP_ACCESS_LOG` 关掉。
 */
final class RequestLogMiddleware implements MiddlewareInterface
{
    private readonly Logger $logger;

    public function __construct(?Logger $logger = null)
    {
        $this->logger = $logger ?? LoggerFactory::make('http');
    }

    public function process(Request $request, callable $handler): Response
    {
        $start = microtime(true);
        $response = $handler($request);

        if ((bool) \TypePhpSkeleton\Config\Repository::get('log.http_access_log', false)) {
            $this->logger->info('{method} {path} -> {status} ({ms}ms)', [
                'method' => $request->method,
                'path' => $request->path,
                'status' => $response->status,
                'ms' => round((microtime(true) - $start) * 1000.0, 2),
                'ip' => $request->clientIp,
            ]);
        }
        return $response;
    }
}
