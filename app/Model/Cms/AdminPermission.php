<?php

declare(strict_types=1);

namespace App\Model\Cms;

use TypePhpSkeleton\Orm\Model;

/**
 * 权限项（`typephp_cms.admin_permission`，33 行种子）。
 *
 * 自引用树：`parent_id = 0` 是顶级；`is_menu` 10 作菜单 / 20 不作；`hidden` 10 显示 / 20 隐藏。
 * 后台左侧菜单就是这张表按 `parent_id` + `sort` 递归出来的。
 */
final class AdminPermission extends Model
{
    protected static string $table = 'admin_permission';

    protected static string $database = 'typephp_cms';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public int $parent_id = 0;

    public ?string $name = null;

    public ?string $path = null;

    public ?string $component = null;

    public int $is_menu = 10;

    public ?string $icon = null;

    public string $create_at = '';

    public string $update_at = '';

    public ?int $sort = null;

    public int $hidden = 10;

    /** @return array<int, array<string, mixed>> 顶级菜单树，每个节点带 children */
    public static function menuTree(): array
    {
        $rows = self::query()->orderBy('sort', 'asc')->orderBy('id', 'asc')->get();

        $byParent = [];
        foreach ($rows as $row) {
            $parent = (int) ($row['parent_id'] ?? 0);
            $byParent[$parent][] = $row;
        }

        return self::buildTree($byParent, 0);
    }

    /**
     * @param array<int, list<array<string, mixed>>> $byParent
     * @return list<array<string, mixed>>
     */
    private static function buildTree(array $byParent, int $parentId): array
    {
        $nodes = [];
        foreach ($byParent[$parentId] ?? [] as $row) {
            $row['children'] = self::buildTree($byParent, (int) $row['id']);
            $nodes[] = $row;
        }

        return $nodes;
    }
}
