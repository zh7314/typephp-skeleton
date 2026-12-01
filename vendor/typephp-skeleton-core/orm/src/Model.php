<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm;

use InvalidArgumentException;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Orm\Exception\ModelNotFoundException;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 模型基类。
 *
 * 三条刻意的「不做」：
 *  1. **不做属性魔术**（`__get`/`__set`）：属性全部显式声明为 typed property，
 *     拼错字段名在赋值时就报错，而不是悄悄挂一个动态属性；
 *  2. **不做 snake/camel 自动转换**：属性名就是列名（`display_name` 就写 `display_name`），
 *     省掉一层隐式映射，也避免「到底是哪个名字」的排障成本；
 *  3. **子类不得标 `#[Native]`**：`static::` 依赖 late static binding，而 Native Class
 *     在 AOT 下没有运行时 `zend_class_entry`，`new static()` 会失效。
 *
 * 未知列的两种处理刻意不对称：
 *  - `fromRow()` 遇到模型没声明的列**静默丢弃**（查询结果比模型宽是常态）；
 *  - `create()/updateById()` 遇到模型没声明的键**直接抛异常**（写错字段名若静默丢弃，
 *    会得到「操作成功但什么都没写」这种最难查的 bug）。
 */
abstract class Model
{
    /** 完整表名；DSN 不含 dbname，所以这里要带库名，如 `typephp_test.admin` */
    protected static string $table = '';

    protected static string $primaryKey = 'id';

    /** 数据库 profile；-1 表示走 `database.default_server` */
    protected static int $serverId = -1;

    public static function query(): Builder
    {
        return (new Builder())->table(static::qualifiedTable())->onServer(static::$serverId);
    }

    /**
     * 表名补全：`$table` 只写表名时挂到 `database.default_database` 下。
     *
     * 连接 DSN 不带 dbname（要支持跨库查询），所以「这张表在哪个库」必须显式化；
     * 已经写了 `库.表` 的直接用，模型因此也能指向别的库。
     */
    public static function qualifiedTable(): string
    {
        $table = static::$table;
        if (str_contains($table, '.')) {
            return $table;
        }
        $database = (string) Repository::get('database.default_database', '');

        return $database === '' ? $table : $database . '.' . $table;
    }

    public static function table(): string
    {
        return static::$table;
    }

    public static function primaryKey(): string
    {
        return static::$primaryKey;
    }

    /**
     * 从数据库行造模型：只填声明过的属性，类型按属性默认值的类型转换。
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): static
    {
        $model = new static();
        $model->fill($row);

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        return get_object_vars($this);
    }

    public function getKey(): mixed
    {
        $key = static::$primaryKey;

        return property_exists($this, $key) ? $this->{$key} : null;
    }

    /**
     * @return static|null
     */
    public static function find(mixed $id): ?static
    {
        $row = static::query()->where(static::$primaryKey, '=', $id)->first();

        return $row === null ? null : static::fromRow($row);
    }

    public static function findOrFail(mixed $id): static
    {
        $model = static::find($id);
        if ($model === null) {
            throw ModelNotFoundException::forKey(static::class, static::$primaryKey, $id);
        }

        return $model;
    }

    public static function first(): ?static
    {
        $row = static::query()->orderBy(static::$primaryKey)->first();

        return $row === null ? null : static::fromRow($row);
    }

    /**
     * @return list<static>
     */
    public static function all(): array
    {
        $rows = static::query()->orderBy(static::$primaryKey)->get();
        $models = [];
        foreach ($rows as $row) {
            $models[] = static::fromRow($row);
        }

        return $models;
    }

    public static function paginate(int $page = 1, int $pageSize = 15): Paginator
    {
        $paginator = static::query()->orderBy(static::$primaryKey)->paginate($page, $pageSize);

        $models = [];
        foreach ($paginator->items as $row) {
            $models[] = static::fromRow((array) $row);
        }

        return new Paginator($paginator->page, $paginator->pageSize, $paginator->total, $models);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function create(array $attributes): static
    {
        $data = static::filterAttributes($attributes);
        if ($data === []) {
            throw new InvalidArgumentException('create 需要至少一个字段');
        }

        $model = new static();
        $model->fill($data);

        $id = static::query()->insert($data);
        $key = static::$primaryKey;
        if ($id > 0 && property_exists($model, $key)) {
            // 自增主键回填：不重新查库，省一次往返
            $model->{$key} = static::castTo($model->{$key}, $id);
        }

        return $model;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return int 受影响行数
     */
    public static function updateById(mixed $id, array $attributes): int
    {
        $data = static::filterAttributes($attributes);
        if ($data === []) {
            throw new InvalidArgumentException('updateById 需要至少一个字段');
        }

        return static::query()->where(static::$primaryKey, '=', $id)->update($data);
    }

    public static function deleteById(mixed $id): int
    {
        return static::query()->where(static::$primaryKey, '=', $id)->delete();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function fill(array $row): void
    {
        // get_object_vars 在类作用域内返回「含 protected 的实例属性」，正好是模型的列集合
        $columns = get_object_vars($this);
        foreach ($row as $column => $value) {
            if (!array_key_exists($column, $columns)) {
                continue;
            }
            $this->{$column} = static::castTo($columns[$column], $value);
        }
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private static function filterAttributes(array $attributes): array
    {
        $columns = get_object_vars(new static());
        $data = [];
        foreach ($attributes as $column => $value) {
            if (!array_key_exists($column, $columns)) {
                throw new InvalidArgumentException(
                    '模型 ' . static::class . ' 没有属性：' . $column . '（属性名必须与列名一致）'
                );
            }
            $data[$column] = $value;
        }

        return $data;
    }

    /**
     * 按「属性当前值的类型」转换入参：PDO 未开启 STRINGIFY_FETCHES 时整数已是 int，
     * 但不同驱动/版本可能回字符串，统一在边界处收敛，模型内部类型始终可信。
     */
    private static function castTo(mixed $current, mixed $value): mixed
    {
        if ($value === null) {
            // 非 nullable 属性赋 null 会 TypeError——这是建模错误，早暴露比留个 null 好
            return null;
        }
        if (is_int($current)) {
            return (int) $value;
        }
        if (is_float($current)) {
            return (float) $value;
        }
        if (is_bool($current)) {
            return (bool) $value;
        }
        if (is_string($current)) {
            return (string) $value;
        }

        return $value;
    }
}
