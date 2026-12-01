<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Relations;

use TypePhpSkeleton\Orm\Model;

/**
 * 从属：子表一条 → 父表一条（子表上存父键）。
 *
 * 注意这里的 `foreignKey` 在**父/当前模型**上（如 `user.group_id`），
 * `ownerKey` 在**关联模型**上（如 `group.id`），与 HasMany 正好相反。
 */
final class BelongsTo extends Relation
{
    public function getResults(): ?Model
    {
        $value = $this->parent->{$this->foreignKey};
        if ($value === null || $value === '' || $value === 0) {
            return null;
        }

        $rows = $this->related->newQuery()
            ->where($this->ownerKey, '=', $value)
            ->limit(1)
            ->get();

        return $rows === [] ? null : $this->related->hydrateRows($rows)[0];
    }

    public function eagerLoad(array $models): void
    {
        // 键取自当前模型的 foreignKey，不是 ownerKey
        $keys = $this->distinctValues($models, $this->foreignKey);

        /** @var array<string, Model> $map */
        $map = [];
        if ($keys !== []) {
            $rows = $this->related->newQuery()->whereIn($this->ownerKey, $keys)->get();
            foreach ($this->related->hydrateRows($rows) as $parent) {
                $map[(string) $parent->{$this->ownerKey}] = $parent;
            }
        }

        foreach ($models as $model) {
            $key = (string) $model->{$this->foreignKey};
            $model->setRelation($this->name, $map[$key] ?? null);
        }
    }
}
