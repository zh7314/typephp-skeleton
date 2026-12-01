<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Schema\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Schema\SchemaReader;
use TypePhpSkeleton\Schema\ServerVersion;

/**
 * 纯函数部分：SQL 字段裁剪 + 出参归一化。
 *
 * 不连库也能验证的三件事：
 * 1. 5.7 的 SELECT 里绝不能出现 `IS_VISIBLE / EXPRESSION / SRS_ID`（否则 1054）；
 * 2. PDO 交上来的全是字符串，归一化后必须是 int/bool/null；
 * 3. `STATISTICS` 的逐列行要能聚成索引，函数索引（`COLUMN_NAME` 为 NULL）不能渲染成空列名。
 */
final class SchemaReaderNormalizeTest extends TestCase
{
    public function testIndexColumnsSqlOn57HasNoModernColumns(): void
    {
        $sql = SchemaReader::indexColumnsSql(ServerVersion::parse('5.7.44'));

        self::assertStringNotContainsString('IS_VISIBLE', $sql);
        self::assertStringNotContainsString('EXPRESSION', $sql);
        self::assertStringContainsString('SUB_PART', $sql);
    }

    public function testIndexColumnsSqlOn80And90IncludeModernColumns(): void
    {
        foreach (['8.0.36', '8.4.7', '9.0.1'] as $raw) {
            $sql = SchemaReader::indexColumnsSql(ServerVersion::parse($raw));
            self::assertStringContainsString('IS_VISIBLE', $sql, 'IS_VISIBLE 缺失：' . $raw);
            self::assertStringContainsString('EXPRESSION', $sql, 'EXPRESSION 缺失：' . $raw);
        }
    }

    public function testIndexColumnsSqlOn8012HasVisibilityButNoExpression(): void
    {
        $sql = SchemaReader::indexColumnsSql(ServerVersion::parse('8.0.12'));

        self::assertStringContainsString('IS_VISIBLE', $sql);
        self::assertStringNotContainsString('EXPRESSION', $sql);
    }

    public function testColumnFieldsSqlSrsGated(): void
    {
        self::assertStringNotContainsString('SRS_ID', SchemaReader::columnFieldsSql(ServerVersion::parse('5.7.44')));
        self::assertStringContainsString('SRS_ID', SchemaReader::columnFieldsSql(ServerVersion::parse('9.0.1')));
    }

    public function testNormalizeTableRowCastsNumericStringsToInt(): void
    {
        $row = SchemaReader::normalizeTableRow([
            'name' => 'admin',
            'engine' => 'InnoDB',
            'rows_count' => '16',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '',
        ]);

        self::assertSame('admin', $row['name']);
        self::assertSame(16, $row['rows']);
        self::assertSame(
            ['name', 'engine', 'rows', 'collation', 'comment'],
            array_keys($row),
            '出参键必须固定为小写别名，不随服务端的大小写变化'
        );
    }

    public function testNormalizeTableInfoRowHandlesNullTimesAndNullRows(): void
    {
        $row = SchemaReader::normalizeTableInfoRow([
            'name' => 'v_demo',
            'type' => 'VIEW',
            'engine' => null,
            'rows_count' => null,
            'auto_increment' => null,
            'data_length' => null,
            'index_length' => null,
            'collation' => null,
            'comment' => null,
            'created_at' => null,
            'updated_at' => null,
        ]);

        self::assertSame('', $row['engine'], '视图的 ENGINE 是 NULL，不能变成 "null" 字符串');
        self::assertSame(0, $row['rows']);
        self::assertSame(0, $row['auto_increment']);
        self::assertNull($row['created_at']);
        self::assertNull($row['updated_at']);
    }

    public function testNormalizeColumnRowCastsNullable(): void
    {
        $yes = SchemaReader::normalizeColumnRow([
            'name' => 'display_name',
            'type' => 'varchar(64)',
            'nullable' => 'YES',
            'default_value' => null,
            'key' => '',
            'extra' => '',
            'comment' => '显示名',
        ]);
        $no = SchemaReader::normalizeColumnRow([
            'name' => 'id',
            'type' => 'int unsigned',
            'nullable' => 'NO',
            'default_value' => null,
            'key' => 'PRI',
            'extra' => 'auto_increment',
            'comment' => '',
        ]);

        self::assertTrue($yes['nullable']);
        self::assertNull($yes['default']);
        self::assertSame('显示名', $yes['comment']);
        self::assertFalse($no['nullable']);
        self::assertSame('PRI', $no['key']);
        self::assertNull($no['srs_id'], '5.7 的查询没有 srs_id 列，归一化要给 null 而不是报错');
    }

    public function testGroupIndexesMergesRowsAndMarksUniqueness(): void
    {
        $rows = [
            ['name' => 'PRIMARY', 'non_unique' => '0', 'seq' => '1', 'column_name' => 'id', 'sub_part' => null, 'type' => 'BTREE', 'visible' => 'YES'],
            ['name' => 'idx_role_name', 'non_unique' => '1', 'seq' => '1', 'column_name' => 'role', 'sub_part' => null, 'type' => 'BTREE', 'visible' => 'YES'],
            ['name' => 'idx_role_name', 'non_unique' => '1', 'seq' => '2', 'column_name' => 'username', 'sub_part' => '8', 'type' => 'BTREE', 'visible' => 'YES'],
        ];

        $indexes = SchemaReader::groupIndexes($rows);

        self::assertCount(2, $indexes);
        self::assertSame('PRIMARY', $indexes[0]['name']);
        self::assertTrue($indexes[0]['unique']);
        self::assertSame('id', $indexes[0]['columns'][0]['display']);

        self::assertSame('idx_role_name', $indexes[1]['name']);
        self::assertFalse($indexes[1]['unique']);
        self::assertCount(2, $indexes[1]['columns'], '复合索引必须按 SEQ_IN_INDEX 收成两列');
        self::assertSame('role', $indexes[1]['columns'][0]['display']);
        self::assertSame('username(8)', $indexes[1]['columns'][1]['display'], '前缀索要带上长度');
    }

    public function testGroupIndexesRendersFunctionalIndexExpression(): void
    {
        $rows = [
            [
                'name' => 'idx_lower_role',
                'non_unique' => '1',
                'seq' => '1',
                'column_name' => null,
                'sub_part' => null,
                'type' => 'BTREE',
                'visible' => 'YES',
                'expression' => 'lower(`role`)',
            ],
        ];

        $indexes = SchemaReader::groupIndexes($rows);

        self::assertSame('((lower(`role`)))', $indexes[0]['columns'][0]['display'], '函数索引的 COLUMN_NAME 是 NULL，不能渲染成空字符串');
        self::assertSame('lower(`role`)', $indexes[0]['columns'][0]['expression']);
    }

    public function testGroupIndexesWithoutVisibilityColumnLeavesNull(): void
    {
        // 5.7 的查询没有 visible 列：不能凭空造一个 false，否则 UI 会把所有索引显示成「不可见」
        $rows = [
            ['name' => 'PRIMARY', 'non_unique' => '0', 'seq' => '1', 'column_name' => 'id', 'sub_part' => null, 'type' => 'BTREE'],
        ];

        $indexes = SchemaReader::groupIndexes($rows);

        self::assertNull($indexes[0]['visible']);
    }
}
