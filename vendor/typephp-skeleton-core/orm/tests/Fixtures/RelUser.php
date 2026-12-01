<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Fixtures;

use TypePhpSkeleton\Orm\Model;
use TypePhpSkeleton\Orm\Relations\BelongsTo;
use TypePhpSkeleton\Orm\Relations\BelongsToMany;

/** 关联测试用：用户（属于某组，拥有多个角色） */
final class RelUser extends Model
{
    protected static string $table = 'tpc_rel_user';

    public int $id = 0;

    public int $group_id = 0;

    public string $name = '';

    /** 从属：user.group_id → group.id */
    public function group(): BelongsTo
    {
        return $this->belongsTo(new RelGroup(), 'group', 'group_id');
    }

    /** 多对多：user_roles 中间表 */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            new RelRole(),
            'roles',
            'tpc_rel_user_role',
            'user_id',
            'role_id'
        );
    }
}
