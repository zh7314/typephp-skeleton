<?php

declare(strict_types=1);

namespace App\Model\Cms;

use TypePhpSkeleton\Orm\Model;

/**
 * 权限组（`typephp_cms.admin_group`）。
 *
 * `permission_ids` 同样是逗号分隔的 ID 串；`parent_id = 0` 是顶级。
 */
final class AdminGroup extends Model
{
    protected static string $table = 'admin_group';

    protected static string $database = 'typephp_cms';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public int $parent_id = 0;

    public ?string $name = null;

    public ?string $permission_ids = null;

    public int $sort = 255;

    public string $create_at = '';

    public string $update_at = '';

    /** @return array<int, int> */
    public function permissionIds(): array
    {
        $ids = [];
        foreach (explode(',', $this->permission_ids ?? '') as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $ids[] = (int) $trimmed;
            }
        }

        return $ids;
    }
}
