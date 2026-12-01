<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Relations;

use TypePhpSkeleton\Orm\Model;

/**
 * 一对一：父表一条 → 子表一条（子表上有唯一外键）。
 *
 * 与 HasMany 的差别只在于「取第一条」，语义上要求调用方保证唯一性；
 * 不做唯一性校验——那属于数据库约束（UNIQUE KEY）该管的事。
 */
final class HasOne extends Relation
{
    public function getResults(): ?Model
    {
        $value = $this->parent->{$this->ownerKey};
        if ($value === null || $value === '' || $value === 0) {
            return null;
        }

        $rows = $this->related->newQuery()
            ->where($this->foreignKey, '=', $value)
            ->limit(1)
            ->get();

        return $rows === [] ? null : $this->related->hydrateRows($rows)[0];
    }

    public function eagerLoad(array $models): void
    {
        $keys = $this->distinctValues($models, $this->ownerKey);

        /** @var array<string, Model> $map */
        $map = [];
        if ($keys !== []) {
            $rows = $this->related->newQuery()->whereIn($this->foreignKey, $keys)->get();
            foreach ($this->related->hydrateRows($rows) as $child) {
                $key = (string) $child->{$this->foreignKey};
                // 同一父键出现多条时保留第一条，与懒加载的 LIMIT 1 行为一致
                if (!isset($map[$key])) {
                    $map[$key] = $child;
                }
            }
        }

        foreach ($models as $model) {
            $model->setRelation($this->name, $map[(string) $model->{$this->ownerKey}] ?? null);
        }
    }
}
