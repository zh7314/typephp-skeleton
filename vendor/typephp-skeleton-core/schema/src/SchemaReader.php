<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Schema;

use TypePhpSkeleton\Database\DB;

/**
 * `information_schema` 读取器（B6：从 `database\MetadataService` 迁出并扩展）。
 *
 * 三条设计约束：
 * 1. **值一律参数化**：库名/表名只能作绑定值，不进 SQL 字符串（`information_schema` 里也有注入面）。
 * 2. **列集合随版本变**：5.7 没有 `IS_VISIBLE / EXPRESSION / SRS_ID`，直接写进 SELECT 就是 `1054`；
 *    因此索引/列的字段列表由 `indexColumnsSql()`、`columnFieldsSql()` 按能力拼接。
 * 3. **出参归一化**：PDO 默认把所有列都取成字符串，`TABLE_ROWS = "16"`。这里统一成 int/bool/null，
 *    让 5.7 / 8.0 / 9.x 的 JSON 长得一样，前端不用为版本写分支。
 */
final class SchemaReader
{
    private ?ServerVersion $version = null;

    public function __construct(
        private readonly \PDO $pdo,
    ) {
    }

    /**
     * 借用连接执行一次元数据操作，结束后自动归还连接池。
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

    /** 版本只读一次并缓存：一次请求里可能连续查库/表/列/索引 */
    public function version(): ServerVersion
    {
        if ($this->version === null) {
            $this->version = ServerVersion::parse((string) $this->pdo->query('SELECT VERSION()')->fetchColumn());
        }

        return $this->version;
    }

    /**
     * @return array<int, array{name: string, charset: string, collation: string}>
     */
    public function listDatabases(): array
    {
        $rows = $this->pdo->query(
            'SELECT SCHEMA_NAME AS name,
                    DEFAULT_CHARACTER_SET_NAME AS charset,
                    DEFAULT_COLLATION_NAME AS collation
             FROM information_schema.SCHEMATA
             ORDER BY SCHEMA_NAME'
        )->fetchAll(\PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $row) {
            $out[] = self::normalizeDatabaseRow($row);
        }

        return $out;
    }

    /**
     * @return array<int, array{name: string, engine: string, rows: int, collation: string, comment: string}>
     */
    public function listTables(string $database): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME AS name,
                    IFNULL(ENGINE, \'\') AS engine,
                    IFNULL(TABLE_ROWS, 0) AS rows_count,
                    IFNULL(TABLE_COLLATION, \'\') AS collation,
                    IFNULL(TABLE_COMMENT, \'\') AS comment
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             ORDER BY TABLE_NAME'
        );
        $stmt->execute([$database]);

        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[] = self::normalizeTableRow($row);
        }

        return $out;
    }

    /**
     * 单表概要：存储引擎、行数估算、自增值、数据/索引体积、创建与更新时间。
     *
     * @return array<string, mixed>|null
     */
    public function tableInfo(string $database, string $table): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME AS name,
                    TABLE_TYPE AS type,
                    IFNULL(ENGINE, \'\') AS engine,
                    IFNULL(TABLE_ROWS, 0) AS rows_count,
                    IFNULL(AUTO_INCREMENT, 0) AS auto_increment,
                    IFNULL(DATA_LENGTH, 0) AS data_length,
                    IFNULL(INDEX_LENGTH, 0) AS index_length,
                    IFNULL(TABLE_COLLATION, \'\') AS collation,
                    IFNULL(TABLE_COMMENT, \'\') AS comment,
                    CREATE_TIME AS created_at,
                    UPDATE_TIME AS updated_at
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $stmt->execute([$database, $table]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::normalizeTableInfoRow($row);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listColumns(string $database, string $table): array
    {
        $fields = self::columnFieldsSql($this->version());
        $stmt = $this->pdo->prepare(
            'SELECT ' . $fields . '
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute([$database, $table]);

        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[] = self::normalizeColumnRow($row);
        }

        return $out;
    }

    /**
     * 索引按名分组合并：`STATISTICS` 是「一条索引列一行」，这里聚成「一个索引一条」。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listIndexes(string $database, string $table): array
    {
        $fields = self::indexColumnsSql($this->version());
        $stmt = $this->pdo->prepare(
            'SELECT ' . $fields . '
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $stmt->execute([$database, $table]);

        return self::groupIndexes($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * `SHOW ENGINES` 的结果在不同版本里列名大小写不一致（`Engine` / `ENGINE`），这里统一小写输出。
     *
     * @return array<int, array{name: string, support: string, comment: string}>
     */
    public function listEngines(): array
    {
        $out = [];
        foreach ($this->pdo->query('SHOW ENGINES')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $normalized = [];
            foreach ($row as $key => $value) {
                $normalized[strtolower((string) $key)] = (string) $value;
            }
            $out[] = [
                'name' => $normalized['engine'] ?? '',
                'support' => $normalized['support'] ?? '',
                'comment' => $normalized['comment'] ?? '',
            ];
        }

        return $out;
    }

    /** 索引查询的字段列表（按版本能力裁剪，5.7 少两列） */
    public static function indexColumnsSql(ServerVersion $version): string
    {
        $fields = 'INDEX_NAME AS name,
                   NON_UNIQUE AS non_unique,
                   SEQ_IN_INDEX AS seq,
                   COLUMN_NAME AS column_name,
                   SUB_PART AS sub_part,
                   INDEX_TYPE AS type';

        if ($version->supportsIndexVisibility()) {
            $fields .= ', IS_VISIBLE AS visible';
        }
        if ($version->supportsFunctionalIndex()) {
            $fields .= ', EXPRESSION AS expression';
        }

        return $fields;
    }

    /** 列查询的字段列表（`SRS_ID` 只在 8.0.13+ 存在） */
    public static function columnFieldsSql(ServerVersion $version): string
    {
        $fields = 'COLUMN_NAME AS name,
                   COLUMN_TYPE AS type,
                   IS_NULLABLE AS nullable,
                   COLUMN_DEFAULT AS default_value,
                   COLUMN_KEY AS `key`,
                   EXTRA AS extra,
                   COLUMN_COMMENT AS comment,
                   COLUMN_NAME AS column_name';

        if ($version->supportsColumnSrsId()) {
            $fields .= ', SRS_ID AS srs_id';
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{name: string, charset: string, collation: string}
     */
    public static function normalizeDatabaseRow(array $row): array
    {
        return [
            'name' => (string) ($row['name'] ?? ''),
            'charset' => (string) ($row['charset'] ?? ''),
            'collation' => (string) ($row['collation'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{name: string, engine: string, rows: int, collation: string, comment: string}
     */
    public static function normalizeTableRow(array $row): array
    {
        return [
            'name' => (string) ($row['name'] ?? ''),
            'engine' => (string) ($row['engine'] ?? ''),
            'rows' => (int) ($row['rows_count'] ?? 0),
            'collation' => (string) ($row['collation'] ?? ''),
            'comment' => (string) ($row['comment'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function normalizeTableInfoRow(array $row): array
    {
        return [
            'name' => (string) ($row['name'] ?? ''),
            'type' => (string) ($row['type'] ?? ''),
            'engine' => (string) ($row['engine'] ?? ''),
            'rows' => (int) ($row['rows_count'] ?? 0),
            'auto_increment' => (int) ($row['auto_increment'] ?? 0),
            'data_length' => (int) ($row['data_length'] ?? 0),
            'index_length' => (int) ($row['index_length'] ?? 0),
            'collation' => (string) ($row['collation'] ?? ''),
            'comment' => (string) ($row['comment'] ?? ''),
            'created_at' => isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            'updated_at' => isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function normalizeColumnRow(array $row): array
    {
        $default = $row['default_value'] ?? null;

        return [
            'name' => (string) ($row['name'] ?? ''),
            'type' => (string) ($row['type'] ?? ''),
            'nullable' => strtoupper((string) ($row['nullable'] ?? 'NO')) === 'YES',
            'default' => $default === null ? null : (string) $default,
            'key' => (string) ($row['key'] ?? ''),
            'extra' => (string) ($row['extra'] ?? ''),
            'comment' => (string) ($row['comment'] ?? ''),
            'srs_id' => isset($row['srs_id']) && $row['srs_id'] !== null ? (int) $row['srs_id'] : null,
        ];
    }

    /**
     * 把 `STATISTICS` 的逐列行聚成索引。
     *
     * 函数索引在 8.0.13+ 里 `COLUMN_NAME` 是 NULL、`EXPRESSION` 有值；再拼字符串时
     * 直接 `(string) null` 会得到空列名，索引看起来像坏的 —— 这里显式渲染成 `((expr))`。
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function groupIndexes(array $rows): array
    {
        /** @var array<string, array<string, mixed>> $grouped */
        $grouped = [];
        $order = [];

        foreach ($rows as $row) {
            $name = (string) ($row['name'] ?? '');
            if (!isset($grouped[$name])) {
                $visible = $row['visible'] ?? null;
                $grouped[$name] = [
                    'name' => $name,
                    'unique' => (int) ($row['non_unique'] ?? 1) === 0,
                    'type' => (string) ($row['type'] ?? ''),
                    'visible' => $visible === null ? null : (string) $visible === 'YES',
                    'columns' => [],
                ];
                $order[] = $name;
            }

            $grouped[$name]['columns'][] = self::indexColumnEntry($row);
        }

        $out = [];
        foreach ($order as $name) {
            $out[] = $grouped[$name];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{column: string, sub_part: int, expression: string, display: string}
     */
    public static function indexColumnEntry(array $row): array
    {
        $column = (string) ($row['column_name'] ?? '');
        $expression = (string) ($row['expression'] ?? '');
        $subPart = (int) ($row['sub_part'] ?? 0);

        if ($column === '' && $expression !== '') {
            return ['column' => '', 'sub_part' => 0, 'expression' => $expression, 'display' => '((' . $expression . '))'];
        }
        if ($subPart > 0) {
            return ['column' => $column, 'sub_part' => $subPart, 'expression' => '', 'display' => $column . '(' . $subPart . ')'];
        }

        return ['column' => $column, 'sub_part' => 0, 'expression' => '', 'display' => $column];
    }
}
