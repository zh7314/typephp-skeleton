<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\Cms\AdminAuthService;
use App\Service\Cms\MenuService;
use Support\ApiResponse;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 菜单与下拉树（Z4）：`getMenu` + 7 棵 `get*Tree`。
 *
 * 这 8 条都是单段路径（`/api/admin/getMenu`），进不了 `{resource}/{action}` 通配，
 * 所以各自注册显式路由、指向各自的方法（方法名必须字面量，AOT 不能按字符串调）。
 * 树逻辑只有一份，7 个方法各自转调 `tree()`，区别仅是表名。
 */
final class AdminMenuController
{
    public function getMenu(Request $request): Response
    {
        $admin = $this->currentAdmin($request);
        if ($admin === null) {
            return ApiResponse::fail('未登录或登录已过期');
        }

        return ApiResponse::ok(MenuService::menu($admin));
    }

    public function groupTree(Request $request): Response
    {
        return $this->tree($request, 'typephp_cms.admin_group');
    }

    public function menuTree(Request $request): Response
    {
        return $this->tree($request, 'typephp_cms.admin_permission');
    }

    public function newsCateTree(Request $request): Response
    {
        return $this->tree($request, 'typephp_cms.news_cate');
    }

    public function videoCateTree(Request $request): Response
    {
        return $this->tree($request, 'typephp_cms.video_cate');
    }

    public function productCateTree(Request $request): Response
    {
        return $this->tree($request, 'typephp_cms.product_cate');
    }

    public function downloadCateTree(Request $request): Response
    {
        return $this->tree($request, 'typephp_cms.download_cate');
    }

    public function bannerCateTree(Request $request): Response
    {
        return $this->tree($request, 'typephp_cms.banner_cate');
    }

    private function tree(Request $request, string $table): Response
    {
        if ($this->currentAdmin($request) === null) {
            return ApiResponse::fail('未登录或登录已过期');
        }

        return ApiResponse::ok(MenuService::tree($table));
    }

    /** @return array<string, mixed>|null */
    private function currentAdmin(Request $request): ?array
    {
        return AdminAuthService::adminByToken(AdminAuthService::tokenFrom($request));
    }
}
