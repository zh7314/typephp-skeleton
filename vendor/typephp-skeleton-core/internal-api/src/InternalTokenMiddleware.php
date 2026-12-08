<?php

declare(strict_types=1);

namespace TypePhpSkeleton\InternalApi;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 内部接口令牌校验中间件：只挂到 `/internal/*` 路由上。
 *
 * 未配置令牌时**拒绝所有请求**（fail closed）：内部接口默认不可暴露，
 * 空配置不应该是「放行」，否则一个漏配环境就能被任意调用。
 */
final class InternalTokenMiddleware implements MiddlewareInterface
{
    public const HEADER = 'x-internal-token';

    /** 传 null 表示读配置；传空字符串表示「显式未配置」，用于 fail-closed 场景 */
    public function __construct(private readonly ?string $token = null)
    {
    }

    public function process(Request $request, callable $handler): Response
    {
        $expected = $this->token ?? (string) Repository::get('socket.internal_token', '');

        if ($expected === '') {
            return Response::error('internal token not configured', 500);
        }

        $actual = $request->header(self::HEADER);
        if ($actual === '' || !hash_equals($expected, $actual)) {
            return Response::error('forbidden', 403);
        }

        return $handler($request);
    }
}
