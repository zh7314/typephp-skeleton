<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database;

/**
 * 元数据服务：information_schema 封装（phpMyAdmin 元数据浏览器的基座）。
 *
 * 屏蔽 MySQL 5.7 / 8.0 差异；所有值查询走参数化，杜绝注入面。
 */
final class MetadataService
{
    public function __construct(
        private readonly \PDO $pdo,
    ) {
    }

    /**
     * 借用连接执行一次元数据操作，结束后自动归还。
     *
     * @param callable(self): mixed $work
     */
    public static function withServer(int $serverId, callable $work): mixed
    {
        return DB::run(
            static fn (\PDO $pdo): mixed => $work(new self($pdo)),
            $serverId
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function listDatabases(): array
    {
        $stmt = $this->pdo->query(
            'SELECT SCHEMA_NAME AS name, DEFAULT_COLLATION_NAME AS collation
             FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME'
        );
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function listTables(string $database): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS rows_count,
                    TABLE_COLLATION AS collation, TABLE_COMMENT AS comment
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             ORDER BY TABLE_NAME'
        );
        $stmt->execute([$database]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function listColumns(string $database, string $table): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable,
                    COLUMN_DEFAULT AS default_value, COLUMN_KEY AS `key`, EXTRA AS extra,
                    COLUMN_COMMENT AS comment
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute([$database, $table]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function serverVersion(): string
    {
        return (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
    }

    /** MySQL 5.7 = 5.x；8.0+ 有 CHECK 约束、DEFAULT 表达式等差异分支用 */
    public function isMariaDb(): bool
    {
        return str_contains($this->serverVersion(), 'MariaDB');
    }
}
