<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel\Tests\Fixtures;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/** 测试用控制器：覆盖返回值归一化、参数注入、抛异常三条路径 */
final class FixtureController
{
    public function plain(Request $request): array
    {
        return ['ok' => 1, 'path' => $request->path];
    }

    public function html(Request $request): string
    {
        return '<h1>fixture</h1>';
    }

    /**
     * @param int $id 路由参数 `{id:\d+}`
     * @param string $name 可选段，缺省 anonymous
     */
    public function typed(Request $request, int $id, string $name = 'anonymous'): Response
    {
        return Response::json([
            'id' => $id,
            'id_type' => gettype($id),
            'name' => $name,
        ]);
    }

    public function boom(Request $request): Response
    {
        throw new \RuntimeException('kaboom');
    }

    public function ok(Request $request): Response
    {
        return Response::json(['reached' => true]);
    }
}
