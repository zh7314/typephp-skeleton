<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Fixtures;

use TypePhpSkeleton\Orm\Model;
use TypePhpSkeleton\Orm\Relations\HasMany;
use TypePhpSkeleton\Orm\Relations\HasOne;

/** 关联测试用：分组 */
final class RelGroup extends Model
{
    protected static string $table = 'tpc_rel_group';

    public int $id = 0;

    public string $name = '';

    /** 一对多：组内成员 */
    public function users(): HasMany
    {
        return $this->hasMany(new RelUser(), 'users', 'group_id');
    }

    /** 一对一：组内第一个成员（测试用，无唯一约束，只验「取一条」语义） */
    public function firstUser(): HasOne
    {
        return $this->hasOne(new RelUser(), 'firstUser', 'group_id');
    }
}
