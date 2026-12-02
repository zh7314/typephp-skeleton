<?php

declare(strict_types=1);

namespace Tests;

use App\Service\Cms\ResourceService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Support\AdminResource;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * Z3：通用 CRUD 的集成验证（连真库，不可达则 skip）。
 *
 * 重点不是「能不能查」，而是几条会静默出错的契约：
 * - 空串过滤不得生效（否则前端清空搜索框后什么都查不到）；
 * - 列表不得带 longtext（content），否则 news 列表一页几百 KB；
 * - add/save 只接受白名单列（前端传 token/id 不能被写进库）；
 * - 写操作之后自己清理，不污染种子数据。
 */
final class ResourceServiceTest extends TestCase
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

    public function testRegistryCoversAllResources(): void
    {
        $names = AdminResource::names();
        self::assertCount(24, $names);
        foreach ($names as $name) {
            self::assertNotNull(AdminResource::get($name), '资源未登记：' . $name);
        }
    }

    public function testGetListShapeAndCateNesting(): void
    {
        $page = ResourceService::getList('news', ['page' => '1', 'pageSize' => '2']);

        self::assertArrayHasKey('count', $page);
        self::assertArrayHasKey('list', $page);
        self::assertLessThanOrEqual(2, count($page['list']));

        $row = $page['list'][0];
        self::assertArrayHasKey('news_cate', $row);
        self::assertArrayNotHasKey('content', $row, '列表不应返回 content');
    }

    public function testGetListWithoutPageSizeReturnsAll(): void
    {
        $all = ResourceService::getList('news', []);
        self::assertSame($all['count'], count($all['list']));
        self::assertGreaterThan(1, $all['count']);
    }

    public function testEmptyFilterIsIgnored(): void
    {
        $all = ResourceService::getList('newsCate', []);
        $filtered = ResourceService::getList('newsCate', ['is_show' => '']);

        self::assertSame($all['count'], $filtered['count']);
    }

    public function testGetOneMissingThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ResourceService::getOne('news', ['id' => '999999']);
    }

    public function testUnknownResourceThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ResourceService::getList('nope', []);
    }

    public function testAddSaveDeleteLifecycle(): void
    {
        $id = ResourceService::add('news', [
            'news_cate_id' => '6',
            'title' => 'Z3 测试临时新闻',
            'short_title' => 'z3-tmp',
            'is_show' => '10',
            'platform' => 'pc',
            'lang' => 'zh-cn',
            // 白名单外的字段必须被丢弃
            'count' => '999',
            'token' => 'hack',
        ], 5);
        self::assertGreaterThan(0, $id);

        try {
            $row = ResourceService::getOne('news', ['id' => (string) $id]);
            self::assertSame('Z3 测试临时新闻', $row['title']);
            self::assertSame(0, (int) $row['count'], 'count 不在写入白名单里');
            self::assertSame(5, (int) $row['admin_id'], 'admin_id 由当前登录人补上');

            $rows = ResourceService::save('news', ['id' => (string) $id, 'title' => 'Z3 改名']);
            self::assertSame(1, $rows);
            self::assertSame('Z3 改名', ResourceService::getOne('news', ['id' => (string) $id])['title']);
        } finally {
            ResourceService::remove('news', ['id' => (string) $id]);
        }

        $this->expectException(InvalidArgumentException::class);
        ResourceService::remove('news', ['id' => (string) $id]);
    }

    public function testAddWithIdThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ResourceService::add('news', ['id' => '1', 'title' => 'x']);
    }

    /**
     * 前端把 `banner.url` 做成非必填（`rules` 里没有），留空保存时 MySQL 严格模式会 1364。
     * 兼容层必须给「非空且无默认值」的列补类型化默认值，用户才看得到「添加成功」。
     */
    public function testAddFillsNotNullColumnsWithoutDefault(): void
    {
        $id = ResourceService::add('banner', [
            'name' => 'Z8 填充测试 banner',
            'platform' => 'PC',
            'lang' => 'zh-CN',
        ]);
        self::assertGreaterThan(0, $id);

        try {
            $row = ResourceService::getOne('banner', ['id' => (string) $id]);
            self::assertArrayHasKey('url', $row);
            self::assertSame('', (string) $row['url'], 'url 非空无默认值，应补空串而不是报 1364');
        } finally {
            ResourceService::remove('banner', ['id' => (string) $id]);
        }
    }

    public function testAdminPasswordIsHashedOnAdd(): void
    {
        $id = ResourceService::add('admin', [
            'name' => 'z3-tmp-admin',
            'password' => 'secret',
            'salt' => 'zzzz',
            'status' => '10',
            'is_admin' => '10',
        ]);
        self::assertGreaterThan(0, $id);

        try {
            $row = ResourceService::getOne('admin', ['id' => (string) $id]);
            self::assertSame(md5(md5('secret' . 'zzzz')), $row['password']);
            self::assertSame('zzzz', $row['salt']);
        } finally {
            ResourceService::remove('admin', ['id' => (string) $id]);
        }
    }

    public function testAdminAddWithoutPasswordThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ResourceService::add('admin', ['name' => 'z3-tmp-no-pwd']);
    }

    /**
     * `file.create_at` 是 int unsigned 时间戳，不是 datetime；
     * 写 datetime 串会被 MySQL 静默截断成 0（`Data truncated`），上传台账全是 1970 年。
     */
    public function testFileResourceUsesUnixTimestamp(): void
    {
        $id = ResourceService::add('file', [
            'file_name' => 'z3-tmp.txt',
            'file_path' => '/upload/file/z3-tmp.txt',
            'file_size' => '12',
        ]);
        self::assertGreaterThan(0, $id);

        try {
            $row = ResourceService::getOne('file', ['id' => (string) $id]);
            self::assertSame(12, (int) $row['file_size']);
            $stamp = (int) $row['create_at'];
            self::assertGreaterThan(1700000000, $stamp, 'file.create_at 必须是 unix 时间戳');
        } finally {
            ResourceService::remove('file', ['id' => (string) $id]);
        }
    }
}
