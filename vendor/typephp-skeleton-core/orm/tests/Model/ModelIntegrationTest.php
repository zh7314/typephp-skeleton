<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Model;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Orm\Exception\ModelNotFoundException;
use TypePhpSkeleton\Orm\Tests\Fixtures\AdminModel;

/**
 * 集成测试：需要可连通的 mysql80 且 `typephp_test.admin` 存在，否则跳过。
 *
 * 锁的是「模型真的能读写」：`new static()` + `static::` 的 late static binding
 * 在普通 PHP 下必然通过，但 AOT 编译后是否仍然成立要另外看编译结果——
 * 这里能过的前提是运行时 `zend_class_entry` 存在。
 */
final class ModelIntegrationTest extends TestCase
{
    private const PROBE_PREFIX = 'tpc_model_probe_';

    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \Config\Database::DEFAULT_SERVER);
            $ok = $pdo->query("SHOW TABLES FROM typephp_test LIKE 'admin'")->fetchColumn() !== false;
            unset($pdo);
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (!$ok) {
            self::markTestSkipped('typephp_test.admin 不存在（初始化 SQL 未执行）');
        }
    }

    protected function tearDown(): void
    {
        // 探针必须清干净：模型测试写的是真实表，残留会污染后续统计
        AdminModel::query()->where('username', 'like', self::PROBE_PREFIX . '%')->delete();
    }

    public function testFindAndFindOrFail(): void
    {
        $model = AdminModel::find(1);
        self::assertNotNull($model);
        self::assertSame(1, $model->id);

        self::assertNull(AdminModel::find(999999));

        $found = AdminModel::findOrFail(1);
        self::assertSame(1, $found->id);
    }

    public function testFindOrFailThrows(): void
    {
        $this->expectException(ModelNotFoundException::class);

        AdminModel::findOrFail(999999);
    }

    public function testFirstAndAll(): void
    {
        $first = AdminModel::first();
        self::assertNotNull($first);

        $all = AdminModel::all();
        self::assertGreaterThanOrEqual(16, count($all));
        self::assertInstanceOf(AdminModel::class, $all[0]);
    }

    public function testCreateFindUpdateDelete(): void
    {
        $username = self::PROBE_PREFIX . 'crud';

        $created = AdminModel::create([
            'username' => $username,
            'display_name' => '模型探针',
            'role' => 'viewer',
        ]);

        self::assertGreaterThan(0, $created->id, 'create 应回填自增主键');
        self::assertSame($username, $created->username);

        $loaded = AdminModel::find($created->id);
        self::assertNotNull($loaded);
        self::assertSame('模型探针', $loaded->display_name);

        $affected = AdminModel::updateById($created->id, ['role' => 'auditor']);
        self::assertSame(1, $affected);
        self::assertSame('auditor', AdminModel::findOrFail($created->id)->role);

        self::assertSame(1, AdminModel::deleteById($created->id));
        self::assertNull(AdminModel::find($created->id));
    }

    public function testPaginateSlicesAndCounts(): void
    {
        $page1 = AdminModel::paginate(1, 5);
        self::assertSame(1, $page1->page);
        self::assertSame(5, $page1->pageSize);
        self::assertGreaterThanOrEqual(16, $page1->total);
        self::assertCount(5, $page1->items);
        self::assertSame((int) ceil($page1->total / 5), $page1->pages);
        self::assertInstanceOf(AdminModel::class, $page1->items[0]);

        $page2 = AdminModel::paginate(2, 5);
        self::assertCount(5, $page2->items);
        self::assertNotSame(
            $page1->items[0]->id,
            $page2->items[0]->id,
            '第二页不应和第一页是同一条'
        );

        $array = $page1->toArray();
        self::assertIsArray($array['items'][0]);
        self::assertArrayHasKey('username', $array['items'][0]);
    }

    public function testPaginateBeyondLastPageReturnsEmptyItems(): void
    {
        $paginator = AdminModel::paginate(9999, 15);

        self::assertSame([], $paginator->items);
        self::assertGreaterThan(0, $paginator->total, '总数仍应正确');
    }

    /**
     * 中文往返必须原样回来。
     *
     * 这条用例存在的理由很具体：种子里 16 行 `display_name` 曾经是「双重编码」的
     * （UTF-8 字节被当 latin1 再存一次，`超级管理员` 变成 `è¶…çº§…`），
     * 而当时所有用例都只查 ASCII 字段，所以一路绿着没人发现。
     */
    public function testChineseRoundTripStaysUtf8(): void
    {
        $text = '中文探针·管理员';
        $username = self::PROBE_PREFIX . 'utf8';

        $created = AdminModel::create([
            'username' => $username,
            'display_name' => $text,
            'role' => 'viewer',
        ]);

        $loaded = AdminModel::findOrFail($created->id);
        self::assertSame($text, $loaded->display_name);
        self::assertSame(mb_strlen($text), mb_strlen($loaded->display_name), '字符数变多说明被二次编码了');

        AdminModel::deleteById($created->id);
    }
}
