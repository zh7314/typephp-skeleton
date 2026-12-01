<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Fixtures;

use TypePhpSkeleton\Orm\Model;

/**
 * 测试用模型：映射 typephp_test.admin（列：id/username/display_name/role/created_at）。
 *
 * 属性名与列名严格一致，属性类型就是模型的「可信类型」。
 */
final class AdminModel extends Model
{
    protected static string $table = 'admin';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public string $username = '';

    public string $display_name = '';

    public string $role = 'viewer';

    public string $created_at = '';
}
