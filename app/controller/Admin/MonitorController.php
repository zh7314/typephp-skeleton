<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\Cms\AdminAuthService;
use App\Service\Cms\MonitorService;
use Support\AdminInput;
use Support\ApiResponse;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 后台监控（Z6）：`monitor/{overview|tableStatus|slowList|cleanSlow}`。
 *
 * 走 `{resource}/{action}` 通配路由，由 `AdminDispatchController` 分流过来；
 * 鉴权在通配入口已做，这里再取一次 admin 仅用于日志上下文。
 */
final class MonitorController
{
    public function handle(Request $request, string $action): Response
    {
        if (AdminAuthService::adminByToken(AdminAuthService::tokenFrom($request)) === null) {
            return ApiResponse::fail('未登录或登录已过期');
        }

        return match ($action) {
            'overview' => ApiResponse::ok(MonitorService::overview()),
            'tableStatus' => ApiResponse::ok(MonitorService::tableStatus()),
            'slowList' => ApiResponse::ok(MonitorService::slowList(
                AdminInput::int($request, 'page', 1),
                AdminInput::int($request, 'pageSize', 20),
                AdminInput::int($request, 'minMs', MonitorService::SLOW_MS),
            )),
            'cleanSlow' => ApiResponse::ok([
                'rows' => MonitorService::cleanSlow(
                    AdminInput::int($request, 'minMs', MonitorService::SLOW_MS),
                    AdminInput::int($request, 'days', 7),
                ),
            ], '清理完成'),
            default => ApiResponse::notFound('未实现：monitor/' . $action),
        };
    }
}
