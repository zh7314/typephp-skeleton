<?php

declare(strict_types=1);

namespace App\Service\Cms;

use App\Model\Cms\News;
use InvalidArgumentException;
use TypePhpSkeleton\Orm\Paginator;

/**
 * 新闻列表 / 详情的查询编排（B8）。
 *
 * 三件事是这里唯一的职责，控制器只管取参数和出 JSON：
 * 1. **白名单**：排序字段、方向、筛选值全部显式校验，任何用户串都不进 SQL 结构位；
 * 2. **分组**：关键字走 `whereAnyLike()`，出来的是 `(title LIKE ? OR short_title LIKE ?)` 带括号；
 * 3. **列裁剪**：列表不拖 `content` / `pics` / `seo_*`（longtext + 冗余），详情才整行返回。
 */
final class NewsQuery
{
    /** 允许排序的列（不在白名单直接抛，绝不把用户串拼进 ORDER BY） */
    public const SORTABLE = ['id', 'sort', 'count', 'create_at', 'update_at'];

    /** 列表返回的列：列表页不需要正文 */
    public const LIST_COLUMNS = [
        'id', 'news_cate_id', 'title', 'short_title', 'admin_id', 'count',
        'is_show', 'sort', 'start_time', 'end_time', 'create_at', 'update_at',
        'pic', 'platform', 'lang',
    ];

    /** 关键字搜索参与列（同时限定搜索面，避免误伤 content 这种大字段） */
    public const SEARCH_COLUMNS = ['title', 'short_title'];

    /**
     * @param array{cate?: int, isShow?: int, platform?: string, lang?: string, keyword?: string} $filters
     * @throws InvalidArgumentException 排序字段 / 方向不合法
     */
    public static function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortBy,
        string $sortDir
    ): Paginator {
        if (!in_array($sortBy, self::SORTABLE, true)) {
            throw new InvalidArgumentException('不支持的排序字段：' . $sortBy);
        }
        if ($sortDir !== 'asc' && $sortDir !== 'desc') {
            throw new InvalidArgumentException('排序方向只能是 asc / desc：' . $sortDir);
        }

        $query = News::query()->select(self::LIST_COLUMNS);

        $cate = (int) ($filters['cate'] ?? 0);
        if ($cate > 0) {
            $query = $query->where('news_cate_id', $cate);
        }
        $isShow = (int) ($filters['isShow'] ?? 0);
        if ($isShow > 0) {
            $query = $query->where('is_show', $isShow);
        }
        $platform = self::code($filters['platform'] ?? '');
        if ($platform !== '') {
            $query = $query->where('platform', $platform);
        }
        $lang = self::code($filters['lang'] ?? '');
        if ($lang !== '') {
            $query = $query->where('lang', $lang);
        }
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query = $query->whereAnyLike(self::SEARCH_COLUMNS, $keyword);
        }

        // 次级排序固定 id DESC：主排序值相同（比如 sort 都是 1）时顺序才不会每次翻页乱跳
        return $query->orderBy($sortBy, $sortDir)->orderBy('id', 'desc')->paginate($page, $pageSize);
    }

    /**
     * 详情：整行 + 关联分类摊平成 `cate` 键。
     *
     * @return array<string, mixed>|null
     */
    public static function detail(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $news = News::find($id);
        if ($news === null) {
            return null;
        }

        $row = $news->toRow();
        $cate = $news->cate()->getResults();
        $row['cate'] = $cate === null ? null : $cate->toRow();

        return $row;
    }

    /**
     * `platform` / `lang` 这类短码只允许字母数字、下划线、中划线。
     *
     * 不是防注入（本来就参数绑定），而是防「一个 500 字符的串」把所有行都过滤成 0 条后
     * 在日志里留一堆垃圾；顺便把非法值收敛成「不过滤」。
     */
    private static function code(mixed $value): string
    {
        $text = trim((string) $value);
        if ($text === '' || strlen($text) > 20) {
            return '';
        }
        if (preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return '';
        }

        return $text;
    }
}
