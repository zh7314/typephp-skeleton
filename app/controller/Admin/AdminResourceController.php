<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\Cms\ResourceService;
use Support\AdminInput;
use Support\ApiResponse;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 24 个资源的通用动作入口（Z3）。
 *
 * 只有 6 个分支：资源之间的差异（表、列白名单、筛选列、分类关联）全在
 * `Support\AdminResource` 的注册表里，由 `ResourceService` 按配置执行。
 * 之所以不按「每资源一个控制器」拆，是因为 TypePHP AOT 不允许
 * `$obj->{$method}()` 这类动态调用，24 个子类各自写一遍 match 纯属复制；
 * 而资源差异本来就是数据。详见 `Support\AdminResource` 顶部注释。
 *
 * 异常统一抛给 `AdminDispatchController::dispatch()` 的 catch：
 * `InvalidArgumentException` → `code=400`，其它 → `code=500`。
 */
final class AdminResourceController
{
    public function handle(Request $request, string $resource, string $action, int $adminId = 0): Response
    {
        $params = AdminInput::params($request);

        return match ($action) {
            'getList' => ApiResponse::ok(ResourceService::getList($resource, $params)),
            'getAll' => ApiResponse::ok(ResourceService::getAll($resource, $params)),
            'getOne' => ApiResponse::ok(ResourceService::getOne($resource, $params)),
            'add' => ApiResponse::ok(['id' => ResourceService::add($resource, $params, $adminId)], '添加成功'),
            'save' => ApiResponse::ok(['rows' => ResourceService::save($resource, $params)], '保存成功'),
            'delete' => ApiResponse::ok(['rows' => ResourceService::remove($resource, $params)], '删除成功'),
            default => ApiResponse::notFound('未实现：' . $resource . '/' . $action),
        };
    }
}
