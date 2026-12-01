<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Fixtures;

use TypePhpSkeleton\Orm\Model;

/** 关联测试用：角色（多对多的另一侧） */
final class RelRole extends Model
{
    protected static string $table = 'tpc_rel_role';

    public int $id = 0;

    public string $name = '';
}
