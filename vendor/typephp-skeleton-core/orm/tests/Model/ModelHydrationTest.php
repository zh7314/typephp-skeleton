<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Model;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Orm\Tests\Fixtures\AdminModel;

/**
 * 纯填充/转换测试：不连库。
 *
 * 这里锁的是「模型内部类型可信」这条约定：数据库回来的字符串会被转成属性声明的类型，
 * 上层拿到的 `$model->id` 一定是 int，不用在每个调用点再 `(int)` 一次。
 */
final class ModelHydrationTest extends TestCase
{
    public function testFromRowCastsToDeclaredTypes(): void
    {
        $model = AdminModel::fromRow([
            'id' => '11',
            'username' => 'audit_li',
            'display_name' => '审计李',
            'role' => 'auditor',
            'created_at' => '2026-11-21 10:02:11',
        ]);

        self::assertSame(11, $model->id);
        self::assertSame('audit_li', $model->username);
        self::assertSame('auditor', $model->role);
        self::assertSame(11, $model->getKey());
    }

    public function testUnknownColumnsAreDropped(): void
    {
        $model = AdminModel::fromRow([
            'id' => 1,
            'username' => 'probe',
            'password_hash' => 'secret-hash',
        ]);

        self::assertSame(
            ['id', 'username', 'display_name', 'role', 'created_at'],
            array_keys($model->toRow())
        );
        self::assertArrayNotHasKey('password_hash', $model->toRow());
    }

    public function testToRowRoundTrip(): void
    {
        $row = [
            'id' => 3,
            'username' => 'viewer_ops',
            'display_name' => '运维只读',
            'role' => 'viewer',
            'created_at' => '2026-11-21 10:02:11',
        ];

        self::assertSame($row, AdminModel::fromRow($row)->toRow());
    }

    public function testFreshModelHasDefaultValues(): void
    {
        $row = (new AdminModel())->toRow();

        self::assertSame(0, $row['id']);
        self::assertSame('', $row['username']);
        self::assertSame('viewer', $row['role']);
    }

    public function testCreateRejectsUnknownAttributeBeforeTouchingDatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // 写错字段名必须当场失败：静默丢弃会得到「返回成功但没写入」的假象
        AdminModel::create(['username' => 'x', 'displayName' => '写错的名字']);
    }

    public function testCreateRejectsEmptyAttributes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AdminModel::create([]);
    }

    public function testUpdateByIdRejectsUnknownAttributeBeforeTouchingDatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AdminModel::updateById(1, ['role_typo' => 'super']);
    }

    public function testTableAndPrimaryKeyAreExposed(): void
    {
        self::assertSame('admin', AdminModel::table());
        self::assertSame('id', AdminModel::primaryKey());
    }

    public function testQualifiedTableUsesDefaultDatabase(): void
    {
        // 连接 DSN 不带 dbname，所以模型必须能自己补全库名
        self::assertSame('typephp_test.admin', AdminModel::qualifiedTable());
        self::assertStringContainsString('FROM `typephp_test`.`admin`', AdminModel::query()->compile()->sql);
    }
}
