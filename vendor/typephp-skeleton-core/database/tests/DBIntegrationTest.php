<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Database\DB;

/**
 * 集成测试：需要可连通的 mysql80（compose 内 `docker compose up -d mysql80`）。
 * 连不上则跳过，保证「无数据库环境也能跑单测」；依赖 typephp_test.admin 种子表。
 */
final class DBIntegrationTest extends TestCase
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

    public function testRunBorrowsAndReturnsConnection(): void
    {
        $value = DB::run(
            static fn (PDO $pdo): string => (string) $pdo->query('SELECT 1')->fetchColumn(),
            $this->serverId
        );

        self::assertSame('1', $value);
    }

    public function testRunReturnsAssocRows(): void
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = DB::run(
            static fn (PDO $pdo): array => $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_ASSOC),
            $this->serverId
        );

        self::assertNotEmpty($rows);
        self::assertArrayHasKey('Database', $rows[0]);
    }

    public function testTransactionCommits(): void
    {
        $name = 'tpc_tx_commit_probe';
        $this->deleteProbe($name);

        DB::transaction(static function (PDO $pdo) use ($name): void {
            $pdo->prepare('INSERT INTO typephp_test.admin (username, display_name, role) VALUES (?, ?, ?)')
                ->execute([$name, '事务探针', 'viewer']);
        }, $this->serverId);

        self::assertSame(1, $this->countProbe($name));
        $this->deleteProbe($name);
    }

    public function testTransactionRollsBackOnException(): void
    {
        $name = 'tpc_tx_rollback_probe';
        $this->deleteProbe($name);

        $caught = '';
        try {
            DB::transaction(static function (PDO $pdo) use ($name): void {
                $pdo->prepare('INSERT INTO typephp_test.admin (username, display_name, role) VALUES (?, ?, ?)')
                    ->execute([$name, '回滚探针', 'viewer']);
                throw new \RuntimeException('boom');
            }, $this->serverId);
        } catch (\RuntimeException $e) {
            $caught = $e->getMessage();
        }

        self::assertSame('boom', $caught);
        self::assertSame(0, $this->countProbe($name));
    }

    private function countProbe(string $username): int
    {
        return (int) DB::run(
            static fn (PDO $pdo): int => (int) $pdo
                ->query("SELECT COUNT(*) FROM typephp_test.admin WHERE username = '" . $username . "'")
                ->fetchColumn(),
            $this->serverId
        );
    }

    private function deleteProbe(string $username): void
    {
        DB::run(
            static fn (PDO $pdo): int => (int) $pdo->exec(
                "DELETE FROM typephp_test.admin WHERE username = '" . $username . "'"
            ),
            $this->serverId
        );
    }
}
