<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Relations;

use TypePhpSkeleton\Orm\Model;

/**
 * 一对多：父表一条 → 子表多条（子表上有外键）。
 */
final class HasMany extends Relation
{
    /**
     * @return list<Model>
     */
    public function getResults(): array
    {
        $value = $this->parent->{$this->ownerKey};
        if ($value === null || $value === '' || $value === 0) {
            return [];
        }

        $rows = $this->related->newQuery()
            ->where($this->foreignKey, '=', $value)
            ->get();

        return $this->related->hydrateRows($rows);
    }

    public function eagerLoad(array $models): void
    {
        $keys = $this->distinctValues($models, $this->ownerKey);

        /** @var array<string, list<Model>> $grouped */
        $grouped = [];
        if ($keys !== []) {
            $rows = $this->related->newQuery()->whereIn($this->foreignKey, $keys)->get();
            foreach ($this->related->hydrateRows($rows) as $child) {
                $grouped[(string) $child->{$this->foreignKey}][] = $child;
            }
        }

        foreach ($models as $model) {
            $model->setRelation($this->name, $grouped[(string) $model->{$this->ownerKey}] ?? []);
        }
    }
}
