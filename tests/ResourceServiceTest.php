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
        // 编辑弹窗靠列表行回填（setData(row)），content 必须在列表里，否则编辑时正文空白
        self::assertArrayHasKey('content', $row, '列表必须带 content，编辑弹窗靠它回显');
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

    /**
     * admin_ui 的列表搜索框传的是「列名」（news 列表传 `title`），不是 `keyword`。
     * 只认 keyword 会静默失效：请求 200、列表不动，纯接口验收测不出来。
     */
    public function testSearchColumnNameIsFuzzy(): void
    {
        $all = ResourceService::getList('news', []);
        $first = $all['list'][0];
        $title = (string) $first['title'];

        // 整串命中
        $exact = ResourceService::getList('news', ['title' => $title]);
        self::assertSame(1, $exact['count'], 'title 精确值应命中 1 条');
        self::assertSame((int) $first['id'], (int) $exact['list'][0]['id']);

        // 前缀命中（证明是 LIKE 而不是精确匹配）
        $prefix = mb_substr($title, 0, 4);
        $fuzzy = ResourceService::getList('news', ['title' => $prefix]);
        self::assertSame(1, $fuzzy['count'], 'title 前缀应模糊命中同一条：' . $prefix);

        // 不存在的前缀 → 0
        $none = ResourceService::getList('news', ['title' => 'zz-不存在的标题-zz']);
        self::assertSame(0, $none['count']);
    }

    /**
     * 精确过滤仍然精确：`is_show` 之类枚举列不能被当成 LIKE 用。
     */
    public function testFilterStaysExactWhileSearchIsFuzzy(): void
    {
        $exact = ResourceService::getList('news', ['is_show' => '1']);
        foreach ($exact['list'] as $row) {
            self::assertSame(1, (int) $row['is_show']);
        }

        $all = ResourceService::getList('news', []);
        self::assertLessThan($all['count'], $exact['count']);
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
            // 口令材料不外发：前端编辑弹窗不需要它，泄露只是风险
            self::assertArrayNotHasKey('password', $row);
            self::assertArrayNotHasKey('salt', $row);

            $pdo = ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));
            $stored = $pdo->query('SELECT password, salt FROM typephp_cms.admin WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
            self::assertSame(md5(md5('secret' . 'zzzz')), (string) ($stored['password'] ?? ''));
            self::assertSame('zzzz', (string) ($stored['salt'] ?? ''));
            unset($pdo);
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

    /**
     * 日志页的日期范围：前端把 `range` 拆成 start_time/end_time，
     * 原版读的是 `time[]`，两边对不上 → 「最近 7 天」点下去没反应。
     */
    public function testLogTimeRangeFiltersByCreateAt(): void
    {
        $all = ResourceService::getList('adminLog', ['page' => '1', 'pageSize' => '0']);
        self::assertGreaterThan(0, (int) $all['count'], 'admin_log 应有种子数据');

        // 覆盖全部历史的窗口：条数不变
        $wide = ResourceService::getList('adminLog', [
            'page' => '1',
            'pageSize' => '0',
            'start_time' => '2000-01-01 00:00:00',
            'end_time' => '2099-12-31 23:59:59',
        ]);
        self::assertSame((int) $all['count'], (int) $wide['count'], '宽窗口不应过滤掉任何行');

        // 2000 年那一天的窗口：一条都没有
        $empty = ResourceService::getList('adminLog', [
            'page' => '1',
            'pageSize' => '0',
            'start_time' => '2000-01-01 00:00:00',
            'end_time' => '2000-01-02 00:00:00',
        ]);
        self::assertSame(0, (int) $empty['count'], '窄窗口应过滤到 0 行');
    }

    /**
     * `time_range` 只对声明过的资源生效：news 的 `start_time` 是「发布时间」，
     * 不能被当成 create_at 的范围，否则编辑列表会被莫名过滤。
     */
    public function testBusinessStartTimeIsNotTreatedAsRange(): void
    {
        $all = ResourceService::getList('news', ['page' => '1', 'pageSize' => '0']);
        $withFakeRange = ResourceService::getList('news', [
            'page' => '1',
            'pageSize' => '0',
            'start_time' => '2000-01-01 00:00:00',
            'end_time' => '2000-01-02 00:00:00',
        ]);
        self::assertSame((int) $all['count'], (int) $withFakeRange['count'], 'news 不应把 start_time 当范围');
    }
}
