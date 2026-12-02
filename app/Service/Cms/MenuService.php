<?php

declare(strict_types=1);

namespace App\Service\Cms;

use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 后台菜单与下拉树（Z4）。
 *
 * 两件事：
 * 1. `getMenu`：把 `admin_permission` 拼成前端要的三段
 *    `{dashboardGrid, permissions, menu}`，并按当前管理员的组权限过滤；
 * 2. 7 棵 `get*Tree`：`id/parent_id` 自关联表折成带 `children` 的树。
 *
 * ⚠️ 与 docs §12 的一处偏差（以数据为准）：文档写「`is_admin=99` 跳过权限校验」，
 * 但库里只有 `admin` 是 `is_admin=10`（组 1，拥有全部 33 条权限），其余 4 个种子账号都是 99
 * 且分属权限递减的组 2~5。若按 99 跳过，权限体系等于不存在。
 * 所以这里按 **`is_admin=10` 为超级管理员**实现，与种子数据的设计意图一致；
 * 若联调时发现参考实现确实相反，只需改 `isSuper()` 一处。
 */
final class MenuService
{
    /** 超级管理员标记（见类注释） */
    public const IS_ADMIN = 10;

    /** @return array{dashboardGrid: list<mixed>, permissions: list<string>, menu: list<array<string, mixed>>} */
    public static function menu(array $admin): array
    {
        $isSuper = self::isSuper($admin);
        $rows = self::menuRows($admin, $isSuper);

        return [
            // 仪表盘卡片目前没有配置来源，先给空数组，前端按「无卡片」渲染
            'dashboardGrid' => [],
            'permissions' => self::permissions($admin, $isSuper),
            'menu' => self::build($rows, 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function tree(string $table): array
    {
        $rows = (new Builder())
            ->table($table)
            ->orderBy('sort', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return self::build($rows, 0);
    }

    // ---------------------------------------------------------------- 内部

    /** @param array<string, mixed> $admin */
    private static function isSuper(array $admin): bool
    {
        return (int) ($admin['is_admin'] ?? 0) === self::IS_ADMIN;
    }

    /**
     * 菜单节点：只取 `is_menu = 10`（20 是接口级权限，不进菜单）。
     *
     * @param array<string, mixed> $admin
     * @return list<array<string, mixed>>
     */
    private static function menuRows(array $admin, bool $isSuper): array
    {
        $query = (new Builder())
            ->table('typephp_cms.admin_permission')
            ->where('is_menu', 10)
            ->orderBy('sort', 'asc')
            ->orderBy('id', 'asc');

        if (!$isSuper) {
            $ids = self::permissionIds($admin);
            if ($ids === []) {
                return [];
            }
            $query = $query->whereIn('id', $ids);
        }

        return $query->get();
    }

    /**
     * 前端按钮级权限：所有 `path` 非空的权限（含接口级），超管拿全集。
     *
     * @param array<string, mixed> $admin
     * @return list<string>
     */
    private static function permissions(array $admin, bool $isSuper): array
    {
        $query = (new Builder())->table('typephp_cms.admin_permission')->orderBy('id', 'asc');
        if (!$isSuper) {
            $ids = self::permissionIds($admin);
            if ($ids === []) {
                return [];
            }
            $query = $query->whereIn('id', $ids);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $path = (string) ($row['path'] ?? '');
            if ($path !== '') {
                $out[] = $path;
            }
        }

        return $out;
    }

    /**
     * 管理员 → 组 → 权限 id 集合（`admin_group.permission_ids` 是逗号分隔的字符串）。
     *
     * @param array<string, mixed> $admin
     * @return list<int>
     */
    private static function permissionIds(array $admin): array
    {
        $groupIds = self::splitIds((string) ($admin['admin_group_ids'] ?? ''));
        if ($groupIds === []) {
            return [];
        }

        $groupRows = (new Builder())
            ->table('typephp_cms.admin_group')
            ->whereIn('id', $groupIds)
            ->get();

        $ids = [];
        foreach ($groupRows as $row) {
            foreach (self::splitIds((string) ($row['permission_ids'] ?? '')) as $id) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /** @return list<int> */
    private static function splitIds(string $text): array
    {
        $ids = [];
        foreach (explode(',', $text) as $part) {
            $part = trim($part);
            if ($part === '' || !ctype_digit($part)) {
                continue;
            }
            $id = (int) $part;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * `parent_id` 递归折叠；`children` 只在有子节点时出现（前端据此判断是否有下级）。
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function build(array $rows, int $parentId): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ((int) ($row['parent_id'] ?? 0) !== $parentId) {
                continue;
            }
            $children = self::build($rows, (int) ($row['id'] ?? 0));
            if ($children !== []) {
                $row['children'] = $children;
            }
            $out[] = $row;
        }

        return $out;
    }
}
