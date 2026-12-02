<?php

declare(strict_types=1);

namespace Tests;

use App\Service\Cms\MenuService;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * Z4：菜单树与下拉树（连真库，不可达则 skip）。
 *
 * 重点是「按权限过滤」这条容易写错又不容易发现的分支：
 * 超管看到全部，普通管理员只能看到自己组权限里的节点，
 * 且 `is_menu=20` 的接口级权限不能出现在菜单里。
 */
final class MenuServiceTest extends TestCase
{
    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));
            $ok = $pdo->query("SHOW TABLES FROM typephp_cms LIKE 'admin_permission'")->fetchColumn() !== false;
            unset($pdo);
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (!$ok) {
            self::markTestSkipped('typephp_cms 未初始化（02_cms.sql 未执行）');
        }
    }

    public function testSuperAdminSeesAllMenus(): void
    {
        $menu = MenuService::menu(['is_admin' => 10, 'admin_group_ids' => '1']);

        self::assertSame([], $menu['dashboardGrid']);
        self::assertNotEmpty($menu['menu']);
        self::assertContains('/website', $menu['permissions']);
        self::assertContains('/api/admin/monitor/overview', $menu['permissions'], '接口级权限也要给前端');
    }

    public function testLimitedAdminOnlySeesOwnPermissions(): void
    {
        // 组 4：1,2,3,17,20,21,22,38 —— 没有 /system 下的大部分菜单
        $menu = MenuService::menu(['is_admin' => 99, 'admin_group_ids' => '4']);

        self::assertNotEmpty($menu['menu']);
        self::assertNotContains('/system/permission/index', $menu['permissions']);
        self::assertContains('/website/download/index', $menu['permissions']);
    }

    public function testAdminWithoutGroupSeesNothing(): void
    {
        $menu = MenuService::menu(['is_admin' => 99, 'admin_group_ids' => '']);

        self::assertSame([], $menu['menu']);
        self::assertSame([], $menu['permissions']);
    }

    public function testMenuNodesAreNestedAndExcludeApiPermissions(): void
    {
        $menu = MenuService::menu(['is_admin' => 10, 'admin_group_ids' => '1']);

        $byPath = [];
        foreach ($menu['menu'] as $root) {
            $byPath[(string) $root['path']] = $root;
        }
        self::assertArrayHasKey('/website', $byPath);
        self::assertArrayHasKey('children', $byPath['/website']);

        $allPaths = [];
        foreach ($menu['permissions'] as $path) {
            $allPaths[] = $path;
        }
        foreach ($menu['menu'] as $root) {
            self::assertNotSame(20, (int) $root['is_menu']);
        }
    }

    public function testCategoryTreeIsNested(): void
    {
        $tree = MenuService::tree('typephp_cms.news_cate');

        self::assertNotEmpty($tree);
        foreach ($tree as $node) {
            self::assertSame(0, (int) $node['parent_id'], '根节点 parent_id 必须是 0');
        }
        // 种子数据里 id=1 有子节点 6、7
        self::assertArrayHasKey('children', $tree[0]);
        self::assertGreaterThanOrEqual(2, count($tree[0]['children']));
    }
}
