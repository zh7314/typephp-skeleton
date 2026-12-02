<?php

declare(strict_types=1);

namespace Tests;

use App\Model\Cms\NewsCate;
use App\Service\Cms\NewsQuery;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * B8：CMS 只读查询的验收用例。
 *
 * 重点不在「能查出数据」，而在四个容易出线上事故的地方：
 * 1. **排序白名单**——用户串不得进 ORDER BY；
 * 2. **关键字分组**——`cate + keyword` 必须有括号，否则别的分类会漏进来；
 * 3. **通配符转义**——`%` / `_` 是字面量，不是「匹配所有」；
 * 4. **列裁剪**——列表不返回 `content`，详情才整行。
 *
 * 依赖 `typephp_cms`（`02_cms.sql`）；没有则该类整体跳过。
 */
final class CmsNewsQueryTest extends TestCase
{
    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));
            $ok = $pdo->query("SHOW TABLES FROM typephp_cms LIKE 'news'")->fetchColumn() !== false;
            unset($pdo);
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (!$ok) {
            self::markTestSkipped('typephp_cms 未初始化（02_cms.sql 未执行）');
        }
    }

    public function testListReturnsTrimmedColumns(): void
    {
        $page = NewsQuery::list([], 1, 3, 'id', 'asc');

        self::assertSame(3, count($page->items));
        /** @var array<string, mixed> $first */
        $first = $page->items[0];
        self::assertArrayHasKey('title', $first);
        self::assertArrayNotHasKey('content', $first, '列表不许拖 longtext 正文');
        self::assertArrayNotHasKey('seo_description', $first);
    }

    public function testFilterByCateOnlyReturnsThatCate(): void
    {
        $page = NewsQuery::list(['cate' => 6], 1, 50, 'id', 'asc');

        self::assertGreaterThan(0, $page->total);
        foreach ($page->items as $item) {
            /** @var array<string, mixed> $item */
            self::assertSame(6, (int) $item['news_cate_id']);
        }
    }

    /**
     * 这条是 B8 的核心回归：`whereAnyLike` 不带括号时，AND/OR 优先级会把别的分类放进来。
     */
    public function testKeywordRespectsOtherFilters(): void
    {
        // 取一个有数据且标题里确实含关键字的分类
        $base = NewsQuery::list(['cate' => 6], 1, 1, 'id', 'asc');
        self::assertGreaterThan(0, $base->total);
        /** @var array<string, mixed> $sample */
        $sample = $base->items[0];
        $title = (string) $sample['title'];
        $keyword = mb_substr($title, 0, 4);

        $filtered = NewsQuery::list(['cate' => 6, 'keyword' => $keyword], 1, 50, 'id', 'asc');
        self::assertGreaterThan(0, $filtered->total, '关键字应当命中至少一条');
        foreach ($filtered->items as $item) {
            /** @var array<string, mixed> $item */
            self::assertSame(6, (int) $item['news_cate_id'], '关键字命中不得越过 cate 过滤（括号分组）');
        }

        // 不存在的分类 + 同一个关键字 → 必须 0 条，证明 OR 没有逃出 AND
        $impossible = NewsQuery::list(['cate' => 999999, 'keyword' => $keyword], 1, 50, 'id', 'asc');
        self::assertSame(0, $impossible->total);
    }

    public function testKeywordWildcardsAreEscaped(): void
    {
        // `%` 若被当成通配符会命中全部 24 条；转义后按字面量搜，命中 0 条
        self::assertSame(0, NewsQuery::list(['keyword' => '%'], 1, 10, 'id', 'asc')->total);
        self::assertSame(0, NewsQuery::list(['keyword' => '_'], 1, 10, 'id', 'asc')->total);
    }

    public function testSortWhitelistRejectsUnknownColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        NewsQuery::list([], 1, 5, "id; DROP TABLE news", 'asc');
    }

    public function testSortDirectionIsStrict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        NewsQuery::list([], 1, 5, 'id', 'sideways');
    }

    public function testSortDescWorks(): void
    {
        $page = NewsQuery::list([], 1, 5, 'create_at', 'desc');

        self::assertGreaterThanOrEqual(2, count($page->items));
        $first = (string) $page->items[0]['create_at'];
        $last = (string) $page->items[1]['create_at'];
        self::assertGreaterThanOrEqual($last, $first, 'create_at DESC 时第一条不早于第二条');
    }

    public function testDetailIncludesCateAndContent(): void
    {
        $row = NewsQuery::detail(1);

        self::assertNotNull($row);
        self::assertArrayHasKey('content', $row, '详情要整行，正文必须有');
        self::assertArrayHasKey('cate', $row);
        /** @var array<string, mixed>|null $cate */
        $cate = $row['cate'];
        self::assertNotNull($cate);
        self::assertNotSame('', (string) $cate['name']);
    }

    public function testDetailMissingIdReturnsNull(): void
    {
        self::assertNull(NewsQuery::detail(999999));
        self::assertNull(NewsQuery::detail(0));
    }

    public function testCateTreeHasChildrenKey(): void
    {
        $tree = NewsCate::tree();

        self::assertNotEmpty($tree);
        foreach ($tree as $node) {
            self::assertSame(0, (int) $node['parent_id']);
            self::assertArrayHasKey('children', $node);
        }
    }
}
