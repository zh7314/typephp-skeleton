<?php

declare(strict_types=1);

namespace App\Model;

use TypePhpSkeleton\Orm\Model;

/**
 * admin 表模型（列：id / username / display_name / role / created_at）。
 *
 * ⚠️ 不要给这个类（以及任何 Model 子类）加 `#[Native]`：
 * 基类用 `new static()` 与 `static::` 做 late static binding，
 * 而 Native Class 在 AOT 下没有运行时 `zend_class_entry`，LSB 会失效。
 */
final class Admin extends Model
{
    /** 只写表名，库名由 `Model::qualifiedTable()` 用 database.default_database 补全 */
    protected static string $table = 'admin';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public string $username = '';

    public string $display_name = '';

    public string $role = 'viewer';

    public string $created_at = '';
}
