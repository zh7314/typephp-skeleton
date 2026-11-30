<?php

declare(strict_types=1);

/**
 * 骨架自检脚本（开发期运行：php tests/run.php）
 * 不参与 tpc 编译（project.yml 已 ignore tests）。
 */

use Support\Autoload;
use TypePhpSkeleton\Kernel\Request;
use TypePhpSkeleton\Kernel\Response;
use TypePhpSkeleton\Kernel\Router;

require_once __DIR__ . '/../support/Autoload.php';
Autoload::boot();

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

// 1. 路由命中
$response = Router::make()->dispatch(new Request('GET', '/'));
check('GET / returns json', $response->status === 200 && str_contains($response->body, 'TypePhpSkeleton'));

// 2. 404
$response = Router::make()->dispatch(new Request('GET', '/nope'));
check('404 on unknown path', $response->status === 404);

// 3. doctor 路由
$response = Router::make()->dispatch(new Request('GET', '/doctor'));
check('GET /doctor returns env info', $response->status === 200 && str_contains($response->body, 'sapi'));

// 4. 配置可静态读取
check('config servers = 2', count(\Config\Database::SERVERS) === 2);
check('collation is utf8mb4_general_ci', \Config\Database::SERVERS[1]['collation'] === 'utf8mb4_general_ci');

exit($failures === 0 ? 0 : 1);
