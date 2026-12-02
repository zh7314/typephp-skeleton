<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\Cms\AdminAuthService;
use App\Service\Cms\AdminLogService;
use App\Service\Cms\PermissionService;
use Support\AdminResource;
use Support\ApiResponse;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 后台兼容层的统一入口（Z1 建骨架，Z3 起接 24 个资源）。
 *
 * 为什么用一条通配路由而不是逐条注册 164 个端点：
 * - 前端全部是 `POST /api/admin/{resource}/{action}`，形态完全一致；
 * - 未实现的端点也必须回 **HTTP 200 + `{"code":404,...}`**（docs §12.1），
 *   而框架的 404 走 `Response::error`（HTTP 404）且 fallback 会强制改回 404，
 *   所以要自己接管「未知 action」这一层。
 *
 * 鉴权放在这一层而不是每个动作里：通配入口是所有资源动作的必经之路，
 * 在这里统一校验 token，新增资源/动作不可能漏掉。
 *
 * 为什么用 `match` 而不是「类名 + 方法名字符串」反射调用：
 * TypePHP 的 AOT 编译要求调用目标静态可解析，`new $class` / `$obj->{$method}()`
 * 这类动态分发会被编译器拒绝或运行期找不到符号。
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

        // 鉴权先于资源判定：未登录时连「哪些资源存在」都不该暴露
        $admin = AdminAuthService::adminByToken(AdminAuthService::tokenFrom($request));
        if ($admin === null) {
            return ApiResponse::fail('未登录或登录已过期');
        }

        // 操作日志（对齐 webman 的 AdminLog 中间件）：写在鉴权之后，才拿得到 admin_id/real_name
        AdminLogService::write($request, $admin, $resource, $action);

        // Z9 接口级权限（对齐 webman 的 AdminCheck）：token 只说明「你是谁」，
        // 这里回答「你能不能调这个模块」。被拒的请求也留在操作日志里，便于事后追。
        $deny = PermissionService::check($admin, (string) $request->path);
        if ($deny !== null) {
            return ApiResponse::fail($deny);
        }

        // Z6 监控：不是表资源，单独分流
        if ($resource === 'monitor') {
            return (new MonitorController())->handle($request, $action);
        }

        // Z3：24 个资源共用一套通用 CRUD，资源差异在 Support\AdminResource 注册表里，
        // 所以这里不需要 24 个分支，只判断「是不是登记过的资源」。
        if (AdminResource::get($resource) !== null) {
            return (new AdminResourceController())->handle($request, $resource, $action, (int) ($admin['id'] ?? 0));
        }

        return ApiResponse::notFound('未实现：' . $resource . '/' . $action);
    }
}
