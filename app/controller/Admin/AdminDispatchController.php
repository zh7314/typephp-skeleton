<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Support\ApiResponse;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 后台兼容层的统一入口（Z1）。
 *
 * 为什么用一条通配路由而不是逐条注册 164 个端点：
 * - 前端全部是 `POST /api/admin/{resource}/{action}`，形态完全一致；
 * - 未实现的端点也必须回 **HTTP 200 + `{"code":404,...}`**（docs §12.1），
 *   而框架的 404 走 `Response::error`（HTTP 404）且 fallback 会强制改回 404，
 *   所以要自己接管「未知 action」这一层；
 * - Z3 起在 `resolve()` 的 match 里逐批加资源分支，路由不用再动。
 *
 * 为什么用 `match` 而不是「类名 + 方法名字符串」反射调用：
 * TypePHP 的 AOT 编译要求调用目标静态可解析，`new $class` / `$obj->{$method}()`
 * 这类动态分发会被编译器拒绝或运行期找不到符号。match 的每个分支都是字面量表达式，
 * 两层结构（先按 resource，再在资源控制器内按 action）能保持完全静态。
 *
 * 异常纪律：兼容层内任何异常都要转成 `{code:400/500,msg}` 的 200 响应，
 * 不能漏到框架的 ExceptionHandler（它按 HTTP 码语义回 500 + `{code,message}`，前端读不懂）。
 */
final class AdminDispatchController
{
    public function dispatch(Request $request, string $resource = '', string $action = ''): Response
    {
        try {
            return $this->resolve($request, $resource, $action);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::fail($e->getMessage());
        } catch (\Throwable $e) {
            error_log('[admin] ' . $resource . '/' . $action . ' ' . get_class($e) . ': ' . $e->getMessage());
            return ApiResponse::fail('服务异常', ApiResponse::CODE_ERROR);
        }
    }

    private function resolve(Request $request, string $resource, string $action): Response
    {
        if ($resource === '' || $action === '') {
            return ApiResponse::notFound('未知接口：缺少 resource 或 action');
        }

        return match ($resource) {
            // Z3 起逐个登记，例如：
            // 'news' => (new AdminNewsController())->handle($request, $action),
            default => ApiResponse::notFound('未实现：' . $resource . '/' . $action),
        };
    }
}
