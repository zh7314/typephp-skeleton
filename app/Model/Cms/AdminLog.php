<?php

declare(strict_types=1);

namespace App\Model\Cms;

use TypePhpSkeleton\Orm\Model;

/**
 * 管理员操作日志（`typephp_cms.admin_log`）。
 *
 * 种子只保留 48 行（原库 5376 行，单条 INSERT 超 60KB 被生成器跳过），结构完整。
 * `data` 是请求参数的序列化串，`admin_id + admin_name` 冗余存一份，后台列表不必再 join。
 */
final class AdminLog extends Model
{
    protected static string $table = 'admin_log';

    protected static string $database = 'typephp_cms';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public ?string $create_at = null;

    public ?string $update_at = null;

    public ?string $method = null;

    public ?string $url = null;

    public ?string $route_name = null;

    public ?string $path = null;

    public ?string $request_ip = null;

    public ?string $data = null;

    public int $admin_id = 0;

    public ?string $admin_name = null;

    public ?string $route_desc = null;
}
