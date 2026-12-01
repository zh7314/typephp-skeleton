<?php

declare(strict_types=1);

namespace App\Model\Cms;

use TypePhpSkeleton\Orm\Model;
use TypePhpSkeleton\Orm\Relations\HasMany;

/**
 * 新闻分类（`typephp_cms.news_cate`，7 行种子）。
 *
 * 自引用树（`parent_id = 0` 是顶级）+ 多端（`platform`）+ 多语言（`lang`）。
 */
final class NewsCate extends Model
{
    protected static string $table = 'news_cate';

    protected static string $database = 'typephp_cms';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public int $parent_id = 0;

    public string $name = '';

    public int $is_show = 10;

    public int $sort = 255;

    public string $create_at = '';

    public string $update_at = '';

    public string $platform = 'PC';

    public string $lang = 'zh-CN';

    /** 分类 → 新闻（`news.news_cate_id`） */
    public function newsList(): HasMany
    {
        return $this->hasMany(new News(), 'news', 'news_cate_id');
    }

    /**
     * 分类树（`parent_id = 0` 为顶级，每个节点带 `children`）。
     *
     * @return list<array<string, mixed>>
     */
    public static function tree(): array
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
