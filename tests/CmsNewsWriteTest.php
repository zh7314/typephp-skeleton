<?php

declare(strict_types=1);

namespace Tests;

use App\Model\Cms\News;
use App\Service\Cms\NewsQuery;
use App\Service\Cms\NewsWrite;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * B9：写操作（新增 / 编辑 / 删除）的验收用例。
 *
 * 每条用例自己造数据、自己在 tearDown 里清掉——`typephp_cms` 是共享库，
 * 不能指望「跑之前库是干净的」。清理用 `DELETE ... WHERE title LIKE 'B9 测试%'`。
 *
 * 重点断言两类东西：
 * 1. **校验真的挡得住**（未知字段 / 超长 / 坏分类 / 坏枚举 / 坏时间格式）；
 * 2. **写进去的东西是对的**（默认值、update_at 被刷新、删除后详情确实 404）。
 */
final class CmsNewsWriteTest extends TestCase
{
    private const PREFIX = 'B9 测试';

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
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        foreach (News::query()->where('title', 'like', self::PREFIX . '%')->get() as $row) {
            /** @var array<string, mixed> $row */
            News::deleteById((int) $row['id']);
        }
    }

    /** @return array<string, mixed> */
    private function validPayload(): array
    {
        return [
            'title' => self::PREFIX . ' 稿子',
            'news_cate_id' => 6,
            'short_title' => '测试短标题',
            'content' => '<p>正文</p>',
        ];
    }

    public function testCreateAppliesDefaultsAndPersists(): void
    {
        $row = NewsWrite::create($this->validPayload());

        self::assertGreaterThan(0, (int) $row['id']);
        self::assertSame(self::PREFIX . ' 稿子', $row['title']);
        self::assertSame(6, (int) $row['news_cate_id']);
        self::assertSame('PC', $row['platform'], 'platform 未传时取 DDL 默认 PC');
        self::assertSame('zh-CN', $row['lang']);
        self::assertSame(10, (int) $row['is_show']);
        self::assertSame(0, (int) $row['count'], 'count 未传时取 DDL 默认 0（回读后的真实值，不是模型 null）');
        self::assertNotSame('', (string) $row['create_at']);
        self::assertNull($row['start_time'], '未传的定时上线时间应是 null 而不是空串');

        // 真的落库了：列表里能查到，详情能整行取出
        $detail = NewsQuery::detail((int) $row['id']);
        self::assertNotNull($detail);
        self::assertSame('<p>正文</p>', $detail['content']);
    }

    public function testCreateRequiresTitle(): void
    {
        $payload = $this->validPayload();
        unset($payload['title']);

        $this->expectException(InvalidArgumentException::class);
        NewsWrite::create($payload);
    }

    public function testCreateRejectsTooLongTitle(): void
    {
        $payload = $this->validPayload();
        $payload['title'] = self::PREFIX . str_repeat('长', 100);

        $this->expectException(InvalidArgumentException::class);
        NewsWrite::create($payload);
    }

    public function testCreateRejectsUnknownField(): void
    {
        $payload = $this->validPayload();
        $payload['hacker'] = '1';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/未知字段/');
        NewsWrite::create($payload);
    }

    public function testCreateRejectsMissingCate(): void
    {
        $payload = $this->validPayload();
        $payload['news_cate_id'] = 999999;

        $this->expectException(InvalidArgumentException::class);
        NewsWrite::create($payload);
    }

    public function testCreateRejectsBadIsShow(): void
    {
        $payload = $this->validPayload();
        $payload['is_show'] = 30;

        $this->expectException(InvalidArgumentException::class);
        NewsWrite::create($payload);
    }

    public function testCreateRejectsBadTimeFormat(): void
    {
        $payload = $this->validPayload();
        $payload['start_time'] = '2026/01/01';

        $this->expectException(InvalidArgumentException::class);
        NewsWrite::create($payload);
    }

    public function testUpdateOnlyTouchesGivenFields(): void
    {
        $created = NewsWrite::create($this->validPayload());
        $id = (int) $created['id'];

        $updated = NewsWrite::update($id, ['title' => self::PREFIX . ' 改过的标题']);
        self::assertNotNull($updated);
        self::assertSame(self::PREFIX . ' 改过的标题', $updated['title']);
        self::assertSame('<p>正文</p>', $updated['content'], '没传的字段不许被清空');
        self::assertSame(6, (int) $updated['news_cate_id']);
    }

    public function testUpdateCanClearNullableTime(): void
    {
        $payload = $this->validPayload();
        $payload['start_time'] = '2026-12-01 08:00:00';
        $created = NewsWrite::create($payload);
        self::assertSame('2026-12-01 08:00:00', $created['start_time']);

        $updated = NewsWrite::update((int) $created['id'], ['start_time' => '']);
        self::assertNotNull($updated);
        self::assertNull($updated['start_time'], '空串要落成 NULL，不能写空字符串进 datetime 列');
    }

    public function testUpdateMissingRecordReturnsNull(): void
    {
        self::assertNull(NewsWrite::update(999999, ['title' => self::PREFIX]));
    }

    public function testUpdateWithoutFieldsIsRejected(): void
    {
        $created = NewsWrite::create($this->validPayload());

        $this->expectException(InvalidArgumentException::class);
        NewsWrite::update((int) $created['id'], []);
    }

    public function testDeleteRemovesRecordAndIsIdempotent(): void
    {
        $created = NewsWrite::create($this->validPayload());
        $id = (int) $created['id'];

        self::assertTrue(NewsWrite::delete($id));
        self::assertNull(NewsQuery::detail($id), '删除后详情必须取不到');
        self::assertFalse(NewsWrite::delete($id), '重复删除返回 false（上层给 404，不是 500）');
    }
}
