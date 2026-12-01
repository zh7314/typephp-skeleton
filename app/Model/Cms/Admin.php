<?php

declare(strict_types=1);

namespace App\Model\Cms;

use TypePhpSkeleton\Orm\Model;

/**
 * CMS 管理员（`typephp_cms.admin`，9 行种子）。
 *
 * 列来自 `docs/sql_bak/web_20261031_0205.sql` 的真实结构：`name/password/salt` 三段存储，
 * `admin_group_ids` 是逗号分隔的权限组 ID（不是中间表），`status` 10 正常 / 20 禁登。
 *
 * 注意与 `App\Model\Admin`（`typephp_test.admin`，B4 的演示表）区分：两者不是同一张表，
 * 这里用 `$database` 指向 CMS 库，避免在每个模型里写死 `库.表`。
 *
 * 可空列一律声明成 `?T = null`，与 DDL 的 `IS_NULLABLE` 对齐；`Model::castTo()` 对 null
 * 不做兜底转换（早暴露建模错误），所以「库允许 NULL」必须在模型里如实写出来。
 */
final class Admin extends Model
{
    protected static string $table = 'admin';

    protected static string $database = 'typephp_cms';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public ?string $name = null;

    public ?string $password = null;

    public ?string $salt = null;

    public int $sex = 10;

    public ?string $email = null;

    public ?string $mobile = null;

    public ?string $login_ip = null;

    public int $status = 10;

    public ?string $avatar = null;

    public ?string $real_name = null;

    public ?string $token_time = null;

    public ?string $admin_group_ids = null;

    public int $is_admin = 99;

    public int $sort = 255;

    public string $create_at = '';

    public string $update_at = '';

    public ?string $token = null;

    /** @return array<int, int> 逗号分隔的权限组 ID */
    public function groupIds(): array
    {
        $ids = [];
        foreach (explode(',', $this->admin_group_ids ?? '') as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $ids[] = (int) $trimmed;
            }
        }

        return $ids;
    }
}
