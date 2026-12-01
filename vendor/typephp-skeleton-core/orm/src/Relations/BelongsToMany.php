<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Relations;

use TypePhpSkeleton\Orm\Model;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 多对多：中间表 + 两侧外键。
 *
 * 查询次数是固定的：懒加载 2 条（中间表取 id + 关联表取记录），
 * 预加载也是 2 条（中间表按 IN 批量取 + 关联表按 IN 批量取），与父记录条数无关。
 *
 * 中间表用 Builder 直查而不是建一个中间模型：它只有两个整数列，造模型反而多一层无意义映射。
 */
final class BelongsToMany extends Relation
{
    protected string $pivotTable;

    /** 中间表里指向当前模型的列 */
    protected string $foreignPivotKey;

    /** 中间表里指向关联模型的列 */
    protected string $relatedPivotKey;

    /** 关联表里的被引用列（默认主键） */
    protected string $relatedKey;

    public function __construct(
        Model $parent,
        Model $related,
        string $name,
        string $pivotTable,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $ownerKey,
        string $relatedKey
    ) {
        parent::__construct($parent, $related, $name, $relatedPivotKey, $ownerKey);
        $this->pivotTable = $pivotTable;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->relatedPivotKey = $relatedPivotKey;
        $this->relatedKey = $relatedKey;
    }

    /**
     * @return list<Model>
     */
    public function getResults(): array
    {
        $value = $this->parent->{$this->ownerKey};
        if ($value === null || $value === '' || $value === 0) {
            return [];
        }

        $pivotRows = $this->pivotQuery()->where($this->foreignPivotKey, '=', $value)->get();
        $ids = [];
        foreach ($pivotRows as $row) {
            $ids[] = $row[$this->relatedPivotKey];
        }

        return $this->loadByIds($ids);
    }

    public function eagerLoad(array $models): void
    {
        $parentKeys = $this->distinctValues($models, $this->ownerKey);

        /** @var array<string, list<mixed>> $idsByParent */
        $idsByParent = [];
        $allIds = [];
        if ($parentKeys !== []) {
            $pivotRows = $this->pivotQuery()
                ->select([$this->foreignPivotKey, $this->relatedPivotKey])
                ->whereIn($this->foreignPivotKey, $parentKeys)
                ->get();
            foreach ($pivotRows as $row) {
                $parentKey = (string) $row[$this->foreignPivotKey];
                $idsByParent[$parentKey][] = $row[$this->relatedPivotKey];
                $allIds[(string) $row[$this->relatedPivotKey]] = $row[$this->relatedPivotKey];
            }
        }

        /** @var array<string, Model> $relatedMap */
        $relatedMap = [];
        if ($allIds !== []) {
            $rows = $this->related->newQuery()->whereIn($this->relatedKey, array_values($allIds))->get();
            foreach ($this->related->hydrateRows($rows) as $model) {
                $relatedMap[(string) $model->{$this->relatedKey}] = $model;
            }
        }

        foreach ($models as $model) {
            $list = [];
            foreach ($idsByParent[(string) $model->{$this->ownerKey}] ?? [] as $id) {
                $found = $relatedMap[(string) $id] ?? null;
                if ($found !== null) {
                    $list[] = $found;
                }
            }
            $model->setRelation($this->name, $list);
        }
    }

    /**
     * @param list<mixed> $ids
     * @return list<Model>
     */
    private function loadByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->related->newQuery()->whereIn($this->relatedKey, $ids)->get();

        return $this->related->hydrateRows($rows);
    }

    private function pivotQuery(): Builder
    {
        // 中间表不是模型，但要按同一套「默认库补全」规则走，否则无 dbname 的 DSN 会报 1046
        return (new Builder())->table(Model::qualify($this->pivotTable))->select([$this->relatedPivotKey]);
    }
}
