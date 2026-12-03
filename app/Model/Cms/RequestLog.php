<?php

declare(strict_types=1);

namespace App\Model\Cms;

use TypePhpSkeleton\Orm\Model;

/**
 * 请求日志（`typephp_cms.request_log`，原库用 utf8mb4_unicode_ci，初始化脚本已统一成 general_ci）。
 *
 * `data` 是 mediumtext，存响应体；`duration_ms` 在写 `return_at` 时算好
 * （慢请求查询直接按这一列过滤 + 索引，不再对每一行做 TIMESTAMPDIFF）。
 */
final class RequestLog extends Model
{
    protected static string $table = 'request_log';

    protected static string $database = 'typephp_cms';

    protected static string $primaryKey = 'id';

    public int $id = 0;

    public string $create_at = '';

    public string $update_at = '';

    public ?string $method = null;

    public ?string $ip = null;

    public ?string $url = null;

    public ?string $params = null;

    public ?string $header = null;

    public ?string $data = null;

    public ?string $return_at = null;

    public ?int $duration_ms = null;
}
