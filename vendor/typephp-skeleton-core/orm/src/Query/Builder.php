<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Query;

use InvalidArgumentException;
use TypePhpSkeleton\Database\DB;
use TypePhpSkeleton\Orm\Paginator;

/**
 * 参数绑定查询构造器。
 *
 * 设计取舍（对 TypePHP AOT 与安全都友好）：
 *  1. **不用 `__call` 魔术方法**：每个方法都显式声明签名与返回类型，
 *     编译期能看到、IDE 能补全、写错方法名立刻报错而不是静默拼出半条 SQL；
 *  2. **值一律 `?` 绑定**，绝不字符串拼接；列名/表名/排序方向走 `Identifier` 白名单；
 *  3. **不提供 `whereRaw()`**：一旦开了原生片段的口子，白名单就形同虚设。
 *     复杂条件请用 `whereIn/between/whereNull` 组合，或写进固定 SQL 用 `DB::select()`；
 *  4. `LIMIT/OFFSET` 由 `(int)` 强转后内联——PDO 原生预处理下 `LIMIT ?` 绑定字符串会报错。
 */
final class Builder
{
    private const OPERATORS = ['=', '!=', '<>', '<', '>', '<=', '>=', 'like', 'not like'];

    private const JOIN_TYPES = ['INNER', 'LEFT', 'RIGHT'];

    private string $table = '';

    private string $alias = '';

    /** @var list<string> */
    private array $columns = ['*'];

    /** @var list<string> 已渲染好的 JOIN 片段 */
    private array $joins = [];

    /** @var list<array{0: string, 1: string, 2: list<mixed>}> [AND|OR, 片段, 绑定值] */
    private array $wheres = [];

    /** @var list<string> */
    private array $groups = [];

    /** @var list<array{0: string, 1: string, 2: list<mixed>}> */
    private array $havings = [];

    /** @var list<string> */
    private array $orders = [];

    private ?int $limit = null;

    private ?int $offset = null;

    private int $serverId = -1;

    public function table(string $table, string $alias = ''): self
    {
        $this->table = Identifier::wrap($table);
        $this->alias = $alias === '' ? '' : Identifier::wrap($alias);

        return $this;
    }

    /** 切换数据库 profile（对应 `Config\Database::SERVERS` 的 id），默认走 `database.default_server` */
    public function onServer(int $serverId): self
    {
        $this->serverId = $serverId;

        return $this;
    }

    /**
     * @param list<string> $columns 支持 `*`、`col`、`table.col`、`col as alias`
     */
    public function select(array $columns = ['*']): self
    {
        if ($columns === []) {
            throw new InvalidArgumentException('select() 至少给一列');
        }
        $this->columns = [];
        foreach ($columns as $column) {
            // 先校验再存，错误在这里就抛，不必等到编译
            $this->columns[] = Identifier::wrapWithAlias($column);
        }

        return $this;
    }

    /**
     * 两种写法：`where('id', 7)` 与 `where('id', '>', 7)`。
     *
     * ⚠️ 这里**不能用 `func_num_args()` 判断传了几个参数**：TypePHP 的 AOT 实现
     * 按「固定形参数量（含默认值）」计数，`where('id', 7)` 会得到 3 而不是 2，
     * 于是把 `7` 当成运算符、直接抛异常。改用变参数组——变参里只装实际传进来的值。
     */
    public function where(string $column, mixed ...$rest): self
    {
        return $this->addWhere('AND', $column, $rest);
    }

    public function orWhere(string $column, mixed ...$rest): self
    {
        return $this->addWhere('OR', $column, $rest);
    }

    /**
     * @param list<mixed> $values 空数组时生成恒假条件（`0 = 1`），不产生 `IN ()` 语法错误
     */
    public function whereIn(string $column, array $values): self
    {
        return $this->addIn('AND', $column, $values, false);
    }

    /**
     * @param list<mixed> $values 空数组时生成恒真条件（`1 = 1`）
     */
    public function whereNotIn(string $column, array $values): self
    {
        return $this->addIn('AND', $column, $values, true);
    }

    public function whereNull(string $column): self
    {
        $this->wheres[] = ['AND', Identifier::wrap($column) . ' IS NULL', []];

        return $this;
    }

    public function whereNotNull(string $column): self
    {
        $this->wheres[] = ['AND', Identifier::wrap($column) . ' IS NOT NULL', []];

        return $this;
    }

    public function between(string $column, mixed $min, mixed $max): self
    {
        $this->wheres[] = ['AND', Identifier::wrap($column) . ' BETWEEN ? AND ?', [$min, $max]];

        return $this;
    }

    /**
     * 多列关键字搜索：`(a LIKE ? OR b LIKE ?)`，分组带括号。
     *
     * 为什么必须成组：`where('cate', 6)->whereAnyLike(['title'], $kw)` 若不带括号，
     * 编译出来是 `WHERE cate = ? AND title LIKE ? OR short_title LIKE ?`，
     * 而 `AND` 优先级高于 `OR`——一条属于别的分类、但 short_title 命中的记录会漏进来。
     * 这是所有后台「关键字 + 其他筛选」组合查询最容易出的线上 bug。
     *
     * `%` `_` `\` 一律转义，用户输入 `100%` 不会被当成通配符（MySQL 默认转义符是 `\`）。
     *
     * @param list<string> $columns 搜索参与的列（白名单来自调用方，这里只做标识符校验）
     */
    public function whereAnyLike(array $columns, string $keyword): self
    {
        if ($columns === []) {
            throw new InvalidArgumentException('whereAnyLike 至少需要一列');
        }

        $needle = '%' . addcslashes($keyword, '%_\\') . '%';
        $parts = [];
        $bindings = [];
        foreach ($columns as $column) {
            $parts[] = Identifier::wrap($column) . ' LIKE ?';
            $bindings[] = $needle;
        }

        $sql = count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')';
        $this->wheres[] = ['AND', $sql, $bindings];

        return $this;
    }

    /**
     * 只接受「列 运算符 列」的结构化 ON：原生 ON 片段等于把注入面又开回来。
     */
    public function join(string $table, string $first, string $operator, string $second): self
    {
        return $this->addJoin('INNER', $table, $first, $operator, $second);
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): self
    {
        return $this->addJoin('LEFT', $table, $first, $operator, $second);
    }

    public function groupBy(string $column): self
    {
        $this->groups[] = Identifier::wrap($column);

        return $this;
    }

    public function having(string $column, mixed ...$rest): self
    {
        $argCount = count($rest);
        if ($argCount === 1) {
            $value = $rest[0];
            $operator = '=';
        } elseif ($argCount === 2) {
            $operator = $rest[0];
            $value = $rest[1];
        } else {
            throw new InvalidArgumentException('having 参数个数必须是 2 或 3');
        }
        if (!is_string($operator)) {
            throw new InvalidArgumentException('having 的运算符必须是字符串');
        }
        $operator = $this->normalizeOperator($operator);
        if ($value === null) {
            $this->havings[] = ['AND', Identifier::wrap($column) . ' IS NULL', []];

            return $this;
        }
        $this->havings[] = ['AND', Identifier::wrap($column) . ' ' . strtoupper($operator) . ' ?', [$value]];

        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $normalized = strtoupper(trim($direction));
        if ($normalized !== 'ASC' && $normalized !== 'DESC') {
            throw new InvalidArgumentException('排序方向只能是 asc/desc：' . $direction);
        }
        $this->orders[] = Identifier::wrap($column) . ' ' . $normalized;

        return $this;
    }

    public function limit(int $limit): self
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('limit 必须是正整数');
        }
        $this->limit = $limit;

        return $this;
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new InvalidArgumentException('offset 不能为负');
        }
        $this->offset = $offset;

        return $this;
    }

    // ---------------------------------------------------------------- 编译

    public function compile(): Compiled
    {
        return new Compiled(
            $this->selectSql(false),
            $this->flatten($this->wheres, $this->havings)
        );
    }

    public function compileCount(): Compiled
    {
        return new Compiled($this->selectSql(true), $this->flatten($this->wheres, $this->havings));
    }

    public function compileExists(): Compiled
    {
        $sql = 'SELECT 1 AS `found`' . $this->fromAndConditions() . ' LIMIT 1';

        return new Compiled($sql, $this->flatten($this->wheres, $this->havings));
    }

    /**
     * @param array<string, mixed> $data
     */
    public function compileInsert(array $data): Compiled
    {
        $this->assertTable();
        if ($data === []) {
            throw new InvalidArgumentException('insert 需要至少一个字段');
        }

        $columns = [];
        $holders = [];
        $bindings = [];
        foreach ($data as $column => $value) {
            $columns[] = Identifier::wrap((string) $column);
            $holders[] = '?';
            $bindings[] = $value;
        }

        $sql = 'INSERT INTO ' . $this->table
            . ' (' . implode(', ', $columns) . ')'
            . ' VALUES (' . implode(', ', $holders) . ')';

        return new Compiled($sql, $bindings);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function compileUpdate(array $data): Compiled
    {
        $this->assertTable();
        if ($data === []) {
            throw new InvalidArgumentException('update 需要至少一个字段');
        }

        $sets = [];
        $bindings = [];
        foreach ($data as $column => $value) {
            $sets[] = Identifier::wrap((string) $column) . ' = ?';
            $bindings[] = $value;
        }

        $sql = 'UPDATE ' . $this->table . ' SET ' . implode(', ', $sets)
            . $this->wheresSql()
            . $this->ordersSql()
            . $this->limitSql();

        return new Compiled($sql, array_merge($bindings, $this->flatten($this->wheres, [])));
    }

    public function compileDelete(): Compiled
    {
        $this->assertTable();

        $sql = 'DELETE FROM ' . $this->table
            . $this->wheresSql()
            . $this->ordersSql()
            . $this->limitSql();

        return new Compiled($sql, $this->flatten($this->wheres, []));
    }

    /**
     * `UPDATE t SET col = col + ?`：读改写交给数据库，避免「先查再写」的竞态。
     */
    public function compileIncrement(string $column, int $amount, bool $decrease = false): Compiled
    {
        $this->assertTable();
        if ($amount < 0) {
            throw new InvalidArgumentException('increment/decrement 的步长必须非负，方向由方法决定');
        }
        $wrapped = Identifier::wrap($column);
        $operator = $decrease ? '-' : '+';

        $sql = 'UPDATE ' . $this->table
            . ' SET ' . $wrapped . ' = ' . $wrapped . ' ' . $operator . ' ?'
            . $this->wheresSql()
            . $this->limitSql();

        return new Compiled($sql, array_merge([$amount], $this->flatten($this->wheres, [])));
    }

    // ---------------------------------------------------------------- 执行

    /**
     * @return list<array<string, mixed>>
     */
    public function get(): array
    {
        $compiled = $this->compile();

        /** @var list<array<string, mixed>> $rows */
        $rows = DB::select($compiled->sql, $compiled->bindings, $this->serverId);

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        $previous = $this->limit;
        $this->limit = 1;
        $rows = $this->get();
        $this->limit = $previous;

        return $rows[0] ?? null;
    }

    public function value(string $column): mixed
    {
        $previousLimit = $this->limit;
        $previousColumns = $this->columns;

        $this->limit = 1;
        $this->columns = [Identifier::wrap($column)];
        $compiled = $this->compile();

        $this->limit = $previousLimit;
        $this->columns = $previousColumns;

        $rows = DB::select($compiled->sql, $compiled->bindings, $this->serverId);
        if ($rows === []) {
            return null;
        }
        $key = array_key_first($rows[0]);

        return $key === null ? null : $rows[0][$key];
    }

    public function count(): int
    {
        $compiled = $this->compileCount();
        $rows = DB::select($compiled->sql, $compiled->bindings, $this->serverId);

        return (int) ($rows[0]['aggregate'] ?? 0);
    }

    /**
     * 分页：先取当前页，再决定要不要 count。
     *
     * 首页（`page=1`）拿回来的行数小于 `pageSize` 时，总数就是这些行数——
     * `OFFSET 0` 下这个推论严格成立，可以省掉一次 `COUNT(*)`。
     * 大表首页因此从两条查询降到一条；`page>1` 或刚好满页时仍走 count。
     *
     * 两次查询之间数据可能变化，`total` 与本页内容理论上可能不一致——这是分页的固有取舍，
     * 不做事务包住的理由是要付出的锁代价远大于「页码边缘波动一行」的影响。
     */
    public function paginate(int $page = 1, int $pageSize = 15): Paginator
    {
        if ($page < 1) {
            throw new InvalidArgumentException('page 从 1 开始');
        }
        if ($pageSize < 1) {
            throw new InvalidArgumentException('pageSize 必须为正整数');
        }

        $previousLimit = $this->limit;
        $previousOffset = $this->offset;
        $this->limit = $pageSize;
        $this->offset = ($page - 1) * $pageSize;
        $items = $this->get();
        $this->limit = $previousLimit;
        $this->offset = $previousOffset;

        $total = ($page === 1 && count($items) < $pageSize) ? count($items) : $this->count();

        return new Paginator($page, $pageSize, $total, $items);
    }

    public function exists(): bool
    {
        $compiled = $this->compileExists();
        $rows = DB::select($compiled->sql, $compiled->bindings, $this->serverId);

        return $rows !== [];
    }

    /**
     * @param array<string, mixed> $data
     * @return int 自增主键；无自增列时为 0
     */
    public function insert(array $data): int
    {
        $compiled = $this->compileInsert($data);

        return DB::insert($compiled->sql, $compiled->bindings, $this->serverId);
    }

    /**
     * @param array<string, mixed> $data
     * @return int 受影响行数
     */
    public function update(array $data): int
    {
        $compiled = $this->compileUpdate($data);

        return DB::execute($compiled->sql, $compiled->bindings, $this->serverId);
    }

    public function delete(): int
    {
        $compiled = $this->compileDelete();

        return DB::execute($compiled->sql, $compiled->bindings, $this->serverId);
    }

    public function increment(string $column, int $amount = 1): int
    {
        $compiled = $this->compileIncrement($column, $amount);

        return DB::execute($compiled->sql, $compiled->bindings, $this->serverId);
    }

    public function decrement(string $column, int $amount = 1): int
    {
        $compiled = $this->compileIncrement($column, $amount, true);

        return DB::execute($compiled->sql, $compiled->bindings, $this->serverId);
    }

    // ---------------------------------------------------------------- 内部

    /**
     * @param list<mixed> $rest 变参：`[value]` 或 `[operator, value]`
     */
    private function addWhere(string $boolean, string $column, array $rest): self
    {
        $argCount = count($rest);
        if ($argCount === 1) {
            $value = $rest[0];
            $operator = '=';
        } elseif ($argCount === 2) {
            $operator = $rest[0];
            $value = $rest[1];
        } else {
            throw new InvalidArgumentException('where 参数个数必须是 2（列, 值）或 3（列, 运算符, 值）');
        }
        if (!is_string($operator)) {
            throw new InvalidArgumentException('where 的运算符必须是字符串');
        }
        $normalized = $this->normalizeOperator($operator);
        $wrapped = Identifier::wrap($column);

        if ($value === null) {
            if ($normalized === '=') {
                $this->wheres[] = [$boolean, $wrapped . ' IS NULL', []];
            } elseif ($normalized === '!=' || $normalized === '<>') {
                $this->wheres[] = [$boolean, $wrapped . ' IS NOT NULL', []];
            } else {
                throw new InvalidArgumentException('与 null 比较只能用 = / != / <>');
            }

            return $this;
        }

        $this->wheres[] = [$boolean, $wrapped . ' ' . strtoupper($normalized) . ' ?', [$value]];

        return $this;
    }

    /**
     * @param list<mixed> $values
     */
    private function addIn(string $boolean, string $column, array $values, bool $negate): self
    {
        $wrapped = Identifier::wrap($column);
        if ($values === []) {
            // 恒假/恒真：比生成 `IN ()` 语法错误更好，且语义正确
            $this->wheres[] = [$boolean, $negate ? '1 = 1' : '0 = 1', []];

            return $this;
        }

        $holders = implode(', ', array_fill(0, count($values), '?'));
        $this->wheres[] = [
            $boolean,
            $wrapped . ($negate ? ' NOT IN (' : ' IN (') . $holders . ')',
            array_values($values),
        ];

        return $this;
    }

    private function addJoin(string $type, string $table, string $first, string $operator, string $second): self
    {
        if (!in_array($type, self::JOIN_TYPES, true)) {
            throw new InvalidArgumentException('不支持的 JOIN 类型：' . $type);
        }
        $normalized = $this->normalizeOperator($operator);
        if ($normalized === 'like' || $normalized === 'not like') {
            throw new InvalidArgumentException('JOIN ON 不支持 LIKE');
        }
        $this->joins[] = $type . ' JOIN ' . Identifier::wrap($table)
            . ' ON ' . Identifier::wrap($first)
            . ' ' . strtoupper($normalized) . ' '
            . Identifier::wrap($second);

        return $this;
    }

    private function normalizeOperator(string $operator): string
    {
        $normalized = strtolower(trim($operator));
        if (!in_array($normalized, self::OPERATORS, true)) {
            throw new InvalidArgumentException('不支持的运算符：' . $operator);
        }

        return $normalized;
    }

    private function selectSql(bool $countOnly): string
    {
        $this->assertTable();
        $columns = $countOnly ? 'COUNT(*) AS `aggregate`' : implode(', ', $this->columns);
        $sql = 'SELECT ' . $columns . $this->fromAndConditions();
        if ($countOnly) {
            return $sql;
        }

        return $sql . $this->ordersSql() . $this->limitSql();
    }

    private function fromAndConditions(): string
    {
        return ' FROM ' . $this->table
            . ($this->alias === '' ? '' : ' AS ' . $this->alias)
            . ($this->joins === [] ? '' : ' ' . implode(' ', $this->joins))
            . $this->wheresSql()
            . ($this->groups === [] ? '' : ' GROUP BY ' . implode(', ', $this->groups))
            . $this->havingsSql();
    }

    private function wheresSql(): string
    {
        return $this->renderConditions('WHERE', $this->wheres);
    }

    private function havingsSql(): string
    {
        return $this->renderConditions('HAVING', $this->havings);
    }

    /**
     * @param list<array{0: string, 1: string, 2: list<mixed>}> $conditions
     */
    private function renderConditions(string $keyword, array $conditions): string
    {
        if ($conditions === []) {
            return '';
        }

        $sql = '';
        foreach ($conditions as $index => $condition) {
            $sql .= ($index === 0 ? ' ' . $keyword . ' ' : ' ' . $condition[0] . ' ') . $condition[1];
        }

        return $sql;
    }

    private function ordersSql(): string
    {
        return $this->orders === [] ? '' : ' ORDER BY ' . implode(', ', $this->orders);
    }

    private function limitSql(): string
    {
        if ($this->limit === null) {
            if ($this->offset !== null) {
                throw new InvalidArgumentException('offset 必须配合 limit 使用（MySQL 不允许裸 OFFSET）');
            }

            return '';
        }

        return ' LIMIT ' . $this->limit
            . ($this->offset === null ? '' : ' OFFSET ' . $this->offset);
    }

    /**
     * 按 SQL 出现顺序摊平绑定值：WHERE 在前，HAVING 在后。
     *
     * @param list<array{0: string, 1: string, 2: list<mixed>}> $wheres
     * @param list<array{0: string, 1: string, 2: list<mixed>}> $havings
     * @return list<mixed>
     */
    private function flatten(array $wheres, array $havings): array
    {
        $bindings = [];
        foreach ($wheres as $where) {
            foreach ($where[2] as $value) {
                $bindings[] = $value;
            }
        }
        foreach ($havings as $having) {
            foreach ($having[2] as $value) {
                $bindings[] = $value;
            }
        }

        return $bindings;
    }

    private function assertTable(): void
    {
        if ($this->table === '') {
            throw new InvalidArgumentException('还没指定表：先调 table()');
        }
    }
}
