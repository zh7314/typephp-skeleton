<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Query;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 集成测试：需要可连通的 mysql80 且 `typephp_test.admin` 存在，否则跳过。
 *
 * 只覆盖「编译结果真的能被 MySQL 接受」这一点——SQL 文本正确不代表能跑，
 * 例如 `LIMIT ?` 这类写法在原生预处理下会直接报错。
 */
final class BuilderIntegrationTest extends TestCase
{
    private int $serverId;

    protected function setUp(): void
    {
        $this->serverId = (int) \Config\Database::DEFAULT_SERVER;
        try {
            $pdo = ConnectionFactory::make($this->serverId);
            $ok = $pdo->query("SHOW TABLES FROM typephp_test LIKE 'admin'")->fetchColumn() !== false;
            unset($pdo);
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (!$ok) {
            self::markTestSkipped('typephp_test.admin 不存在（初始化 SQL 未执行）');
        }
    }

    public function testSelectGetFirstValueCountExists(): void
    {
        $builder = fn (): Builder => (new Builder())->table('typephp_test.admin')->onServer($this->serverId);

        $rows = $builder()->select(['id', 'username'])->orderBy('id')->limit(3)->get();
        self::assertCount(3, $rows);
        self::assertArrayHasKey('username', $rows[0]);

        self::assertNotNull($builder()->first());

        $total = $builder()->count();
        self::assertGreaterThanOrEqual(16, $total);

        self::assertNotNull($builder()->value('username'));
        self::assertTrue($builder()->where('id', 1)->exists());
        self::assertFalse($builder()->where('id', 999999)->exists());
    }

    public function testInsertUpdateDeleteRoundTrip(): void
    {
        $name = 'tpc_orm_probe';
        $this->cleanup($name);

        $id = (new Builder())->table('typephp_test.admin')->onServer($this->serverId)->insert([
            'username' => $name,
            'display_name' => 'ORM 探针',
            'role' => 'viewer',
        ]);
        self::assertGreaterThan(0, $id);

        $row = (new Builder())->table('typephp_test.admin')->onServer($this->serverId)
            ->where('username', $name)->first();
        self::assertSame($name, $row['username'] ?? null);

        $affected = (new Builder())->table('typephp_test.admin')->onServer($this->serverId)
            ->where('id', $id)->update(['role' => 'auditor']);
        self::assertSame(1, $affected);
        self::assertSame(
            'auditor',
            (new Builder())->table('typephp_test.admin')->onServer($this->serverId)->where('id', $id)->value('role')
        );

        $deleted = (new Builder())->table('typephp_test.admin')->onServer($this->serverId)->where('id', $id)->delete();
        self::assertSame(1, $deleted);
        self::assertFalse((new Builder())->table('typephp_test.admin')->onServer($this->serverId)->where('id', $id)->exists());
    }

    private function cleanup(string $username): void
    {
        (new Builder())->table('typephp_test.admin')->onServer($this->serverId)->where('username', $username)->delete();
    }
}
