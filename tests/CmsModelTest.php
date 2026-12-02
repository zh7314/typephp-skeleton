<?php

declare(strict_types=1);

namespace Tests;

use App\Model\Cms\Admin as CmsAdmin;
use App\Model\Cms\AdminGroup;
use App\Model\Cms\AdminLog;
use App\Model\Cms\AdminPermission;
use App\Model\Cms\News;
use App\Model\Cms\NewsCate;
use App\Model\Cms\RequestLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Schema\SchemaReader;

/**
 * B7：CMS 模型 ↔ 真实库结构 的一致性用例。
 *
 * 这里的价值不在「模型能查出行」，而在**表结构一变就立刻红**：
 * 模型属性少一个 → `create()` 少写一列；多一个 → `INSERT` 报 `1054`。
 * 断言方向是「模型属性集合 == 表列集合」，双向都查。
 *
 * 依赖 `docker/mysql80-init/02_cms.sql`（库 `typephp_cms`）；没有则该类整体跳过。
 */
final class CmsModelTest extends TestCase
{
    private int $serverId;

    protected function setUp(): void
    {
        $this->serverId = (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1);
        try {
            $pdo = ConnectionFactory::make($this->serverId);
            $ok = $pdo->query("SHOW TABLES FROM typephp_cms LIKE 'news'")->fetchColumn() !== false;
            unset($pdo);
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (!$ok) {
            self::markTestSkipped('typephp_cms 未初始化（02_cms.sql 未执行）');
        }
    }

    public function testQualifiedTableUsesModelDatabase(): void
    {
        self::assertSame('typephp_cms.news', News::qualifiedTable());
        self::assertSame('typephp_cms.news_cate', NewsCate::qualifiedTable());
        self::assertSame('typephp_cms.admin', CmsAdmin::qualifiedTable());
        self::assertSame('typephp_cms.admin_permission', AdminPermission::qualifiedTable());

        // 没有声明 $database 的模型仍然回落到 database.default_database
        self::assertSame('typephp_test.admin', \App\Model\Admin::qualifiedTable());
    }

    /** @return iterable<string, array{0: object, 1: string}> */
    public static function modelProvider(): iterable
    {
        yield 'admin' => [new CmsAdmin(), 'admin'];
        yield 'admin_group' => [new AdminGroup(), 'admin_group'];
        yield 'admin_permission' => [new AdminPermission(), 'admin_permission'];
        yield 'admin_log' => [new AdminLog(), 'admin_log'];
        yield 'request_log' => [new RequestLog(), 'request_log'];
        yield 'news' => [new News(), 'news'];
        yield 'news_cate' => [new NewsCate(), 'news_cate'];
    }

    /**
     * 双向一致性：模型属性 = 表列（顺序无关）。
     *
     * @param object $model 模型实例（它的 `toRow()` 就是列白名单）
     * @param string $table 期望的表名
     */
    #[DataProvider('modelProvider')]
    public function testModelColumnsMatchTable(object $model, string $table): void
    {
        /** @var array<int, array<string, mixed>> $columns */
        $columns = SchemaReader::withServer(
            $this->serverId,
            static fn (SchemaReader $r): array => $r->listColumns('typephp_cms', $table)
        );

        $schemaColumns = [];
        foreach ($columns as $column) {
            $schemaColumns[] = (string) $column['name'];
        }
        sort($schemaColumns);

        $modelColumns = array_keys($model->toRow());
        sort($modelColumns);

        self::assertSame($schemaColumns, $modelColumns, '模型 ' . $table . ' 的属性与表列不一致');
    }

    public function testNewsPaginationOnRealData(): void
    {
        $page = News::paginate(1, 5);

        self::assertGreaterThanOrEqual(20, $page->total, 'CMS 种子至少 20 条新闻');
        self::assertSame(5, count($page->items));
        self::assertSame((int) ceil($page->total / 5), $page->pages, '非整除时页数要上取整（B5.5 的整除坑回归）');

        $array = $page->toArray();
        /** @var array<string, mixed> $first */
        $first = $array['items'][0];
        self::assertNotSame('', (string) $first['title'], '新闻标题不能为空');
        self::assertSame('PC', (string) $first['platform'], 'platform 默认 PC，说明真实字段穿过了 fromRow');
    }

    public function testNewsBelongsToCate(): void
    {
        $news = News::first();
        self::assertNotNull($news);
        self::assertGreaterThan(0, $news->news_cate_id, '种子新闻必须挂在分类下，否则关联用例没意义');

        $cate = $news->cate()->getResults();
        self::assertNotNull($cate, 'news_cate_id 指向的分类必须存在');

        $row = $cate->toRow();
        self::assertNotSame('', (string) $row['name'], '分类名不能为空');
        self::assertSame($news->news_cate_id, (int) $row['id']);
    }

    public function testPermissionMenuTree(): void
    {
        $tree = AdminPermission::menuTree();

        self::assertNotEmpty($tree, 'admin_permission 有 33 行种子，顶级菜单不应为空');
        foreach ($tree as $node) {
            self::assertArrayHasKey('children', $node, '每个节点都要带 children（没有子节点时为 []）');
            self::assertSame(0, (int) $node['parent_id'], '树的第一层必须 parent_id = 0');
        }
    }

    public function testAdminGroupIdsParsing(): void
    {
        $admin = CmsAdmin::first();
        self::assertNotNull($admin);

        $ids = $admin->groupIds();
        self::assertNotEmpty($ids, '种子管理员的 admin_group_ids 不应为空');
        foreach ($ids as $id) {
            self::assertGreaterThan(0, $id);
        }
    }
}
