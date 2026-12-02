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
 *
 * 出参形状由 admin_ui 决定（见 MonitorService 头部注释）：
 * `tableStatus` 返回裸数组，`cleanSlow` 返回 `{deleted}`，`slowList` 返回 `{count,list}`。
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
            'tableStatus' => ApiResponse::ok(MonitorService::tableStatus(
                AdminInput::int($request, 'limit', 12),
            )),
            'slowList' => ApiResponse::ok(MonitorService::slowList(
                [
                    'keyword' => AdminInput::get($request, 'keyword'),
                    'method' => AdminInput::get($request, 'method'),
                    'min_ms' => AdminInput::int($request, 'min_ms', 0),
                    'start_time' => AdminInput::get($request, 'start_time'),
                    'end_time' => AdminInput::get($request, 'end_time'),
                ],
                AdminInput::int($request, 'page', 0),
                AdminInput::int($request, 'pageSize', 0),
            )),
            'cleanSlow' => ApiResponse::ok([
                'deleted' => MonitorService::cleanSlow(
                    AdminInput::int($request, 'days', 7),
                    AdminInput::int($request, 'minMs', MonitorService::SLOW_MS),
                ),
            ], '清理完成'),
            default => ApiResponse::notFound('未实现：monitor/' . $action),
        };
    }
}
