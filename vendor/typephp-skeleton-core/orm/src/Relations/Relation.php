<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Relations;

use TypePhpSkeleton\Orm\Model;

/**
 * 关联基类。
 *
 * 每个关联持有一份「关联方模型实例」而不是类名字符串：
 * `new $class()` 这种动态类名在 AOT 编译期不可见，而 `new AdminLog()` 写在子类方法里
 * 编译器能看见。所以子类的关联方法统一写成 `return $this->hasMany(new AdminLog(), ...)`。
 *
 * 懒加载：`getResults()` 一次查询（belongsToMany 两次）。
 * 预加载：`eagerLoad($models)` 批量查询后回填，调用方再用 `$model->relation('name')` 取值。
 */
abstract class Relation
{
    protected Model $parent;

    protected Model $related;

    protected string $name;

    /** 子表上的外键列（belongsTo 时是父表上的外键列） */
    protected string $foreignKey;

    /** 父表上的被引用列（默认主键） */
    protected string $ownerKey;

    public function __construct(Model $parent, Model $related, string $name, string $foreignKey, string $ownerKey)
    {
        $this->parent = $parent;
        $this->related = $related;
        $this->name = $name;
        $this->foreignKey = $foreignKey;
        $this->ownerKey = $ownerKey;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * 懒加载：单条父记录取关联结果。
     */
    abstract public function getResults(): mixed;

    /**
     * 预加载：固定次数的查询覆盖全部父记录，避免 N+1。
     *
     * @param list<Model> $models
     */
    abstract public function eagerLoad(array $models): void;

    /**
     * 收集指定列上的键值用于 IN 查询：去重、丢 null / 空串 / 0（自增主键为 0 说明没值）。
     *
     * @param list<Model> $models
     * @return list<mixed>
     */
    protected function distinctValues(array $models, string $column): array
    {
        $values = [];
        foreach ($models as $model) {
            $value = $model->{$column};
            if ($value === null || $value === '' || $value === 0) {
                continue;
            }
            $values[(string) $value] = $value;
        }

        return array_values($values);
    }
}
