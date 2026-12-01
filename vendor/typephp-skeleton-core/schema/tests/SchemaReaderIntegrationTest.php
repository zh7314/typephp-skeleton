<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Schema\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Schema\SchemaReader;
use TypePhpSkeleton\Schema\ServerVersion;

/**
 * 集成测试：连 mysql80 跑真 SQL，验证「能力判据 → 实际列存在」这条链成立。
 *
 * 连不上 MySQL 则整类跳过（与 database 包的集成用例口径一致）。
 * 这里补的正是 AOT 清单里承诺的两条：
 * - `information_schema` 结果的键名口径（我们靠 `AS` 别名固定成小写，不依赖服务端大小写）；
 * - 参数化 + 预处理下 `TABLE_SCHEMA = ?` 的绑定（关掉 EMULATE_PREPARES 后仍然成立）。
 */
final class SchemaReaderIntegrationTest extends TestCase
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

    public function testVersionMatchesServer(): void
    {
        $version = SchemaReader::withServer(
            $this->serverId,
            static fn (SchemaReader $reader): ServerVersion => $reader->version()
        );

        self::assertInstanceOf(ServerVersion::class, $version);
        self::assertGreaterThanOrEqual(5, $version->major);
        self::assertNotSame('unknown', $version->family());
    }

    public function testListDatabasesIncludesTestSchema(): void
    {
        /** @var array<int, array{name: string, charset: string, collation: string}> $rows */
        $rows = SchemaReader::withServer($this->serverId, static fn (SchemaReader $r): array => $r->listDatabases());

        $names = [];
        foreach ($rows as $row) {
            $names[] = $row['name'];
        }
        self::assertContains('typephp_test', $names);

        foreach ($rows as $row) {
            self::assertSame(['name', 'charset', 'collation'], array_keys($row), '键名必须固定小写');
            if ($row['name'] === 'typephp_test') {
                self::assertSame('utf8mb4', $row['charset']);
                self::assertSame('utf8mb4_general_ci', $row['collation']);
            }
        }
    }

    public function testListTablesSeesAdminAsInnodb(): void
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = SchemaReader::withServer($this->serverId, static fn (SchemaReader $r): array => $r->listTables('typephp_test'));

        $admin = null;
        foreach ($rows as $row) {
            if ($row['name'] === 'admin') {
                $admin = $row;
            }
        }

        self::assertNotNull($admin, 'typephp_test 里没有 admin 表');
        self::assertSame('InnoDB', $admin['engine']);
        self::assertSame('utf8mb4_general_ci', $admin['collation']);
        self::assertIsInt($admin['rows'], '行数必须是 int，不能是 PDO 返回的字符串');
        self::assertGreaterThan(0, $admin['rows']);
    }

    public function testListColumnsOnAdmin(): void
    {
        /** @var array<int, array<string, mixed>> $columns */
        $columns = SchemaReader::withServer(
            $this->serverId,
            static fn (SchemaReader $r): array => $r->listColumns('typephp_test', 'admin')
        );

        $byName = [];
        foreach ($columns as $column) {
            $byName[(string) $column['name']] = $column;
        }

        foreach (['id', 'username', 'display_name', 'role', 'created_at'] as $expected) {
            self::assertArrayHasKey($expected, $byName, '缺少列：' . $expected);
        }
        self::assertSame('PRI', $byName['id']['key']);
        self::assertFalse($byName['id']['nullable']);
        self::assertStringContainsString('auto_increment', (string) $byName['id']['extra']);
        self::assertStringContainsString('varchar', (string) $byName['username']['type']);
    }

    public function testListIndexesOnAdminHonoursVisibilityCapability(): void
    {
        /** @var array<int, array<string, mixed>> $indexes */
        $indexes = SchemaReader::withServer(
            $this->serverId,
            static fn (SchemaReader $r): array => $r->listIndexes('typephp_test', 'admin')
        );

        self::assertNotEmpty($indexes);
        self::assertSame('PRIMARY', $indexes[0]['name']);
        self::assertTrue($indexes[0]['unique']);
        self::assertSame('id', $indexes[0]['columns'][0]['display']);

        /** @var ServerVersion $version */
        $version = SchemaReader::withServer($this->serverId, static fn (SchemaReader $r): ServerVersion => $r->version());
        if ($version->supportsIndexVisibility()) {
            self::assertIsBool($indexes[0]['visible'], '8.0+ 必须给出布尔可见性');
        } else {
            self::assertNull($indexes[0]['visible'], '5.7 没有 IS_VISIBLE，必须是 null');
        }
    }

    public function testTableInfoAndEngines(): void
    {
        /** @var array<string, mixed>|null $info */
        $info = SchemaReader::withServer(
            $this->serverId,
            static fn (SchemaReader $r): ?array => $r->tableInfo('typephp_test', 'admin')
        );
        self::assertNotNull($info);
        self::assertSame('admin', $info['name']);
        self::assertSame('BASE TABLE', $info['type']);
        self::assertSame('InnoDB', $info['engine']);
        self::assertGreaterThan(0, $info['auto_increment']);

        /** @var array<int, array{name: string, support: string, comment: string}> $engines */
        $engines = SchemaReader::withServer($this->serverId, static fn (SchemaReader $r): array => $r->listEngines());
        $names = [];
        foreach ($engines as $engine) {
            $names[] = $engine['name'];
        }
        self::assertContains('InnoDB', $names);
        self::assertContains('DEFAULT', array_column($engines, 'support'));
    }

    public function testUnknownTableReturnsNull(): void
    {
        /** @var array<string, mixed>|null $info */
        $info = SchemaReader::withServer(
            $this->serverId,
            static fn (SchemaReader $r): ?array => $r->tableInfo('typephp_test', 'no_such_table_xyz')
        );

        self::assertNull($info);
    }
}
