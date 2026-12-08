<?php

declare(strict_types=1);

namespace App\Controller;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 运行时自检入口（`GET /doctor`）。
 *
 * 默认只回环境信息（要被健康检查轮询，必须便宜）：PHP / SAPI / 扩展 / worker 状态。
 */
final class IndexController
{
    public function doctor(Request $request): Response
    {
        $payload = [
            'php' => PHP_VERSION,
            'sapi' => php_sapi_name(),
            'pdo_mysql' => extension_loaded('pdo_mysql'),
            'swoole' => extension_loaded('swoole'),
            'config' => [
                'app' => (string) \TypePhpSkeleton\Config\Repository::get('app.name', 'TypePhpSkeleton'),
                'version' => (string) \TypePhpSkeleton\Config\Repository::get('app.version', '0.0.0'),
            ],
            // master 模式：worker 数 / 各 worker 的 pid 与处理量（由 MasterHttpServer 定时落盘）
            'workers' => \Support\WorkerStatus::read(),
        ];

        // 健康检查默认必须便宜；`?aot=1` 才跑语言级探针（门禁用来判定 Zend 绿、二进制是否走样）
        if ($request->queryParam('aot', '') === '1') {
            $payload['aot'] = \Support\AotCompat::summarize(\Support\AotCompat::run());
        }

        return Response::json($payload);
    }
}
