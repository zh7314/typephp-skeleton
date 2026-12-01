<?php

declare(strict_types=1);

/**
 * 骨架自检脚本（开发期运行：php tests/run.php）
 * 不参与 tpc 编译（project.yml 已 ignore tests）。
 */

use Support\Autoload;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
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

// 5. A4 路由：405 带 Allow、HEAD 回落到 GET、URL 反查
$response = Router::make()->dispatch(new Request('POST', '/doctor'));
check(
    'POST /doctor → 405 + Allow: GET, HEAD',
    $response->status === 405 && ($response->headers['Allow'] ?? '') === 'GET, HEAD',
);

$response = Router::make()->dispatch(new Request('HEAD', '/doctor'));
check('HEAD /doctor falls back to GET', $response->status === 200);

$collector = Router::make()->collector();
$collector->get('/demo/{id:\d+}[/{tab}]', [\App\Controller\TestController::class, 'echoRequest'], 'demo.show');
$generator = \TypePhpSkeleton\Route\UrlGenerator::fromCollector($collector);
check('UrlGenerator route()', $generator->route('demo.show', ['id' => 9]) === '/demo/9');
check('UrlGenerator optional segment', $generator->route('demo.show', ['id' => 9, 'tab' => 'sql']) === '/demo/9/sql');

exit($failures === 0 ? 0 : 1);
