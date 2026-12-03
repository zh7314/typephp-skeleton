<?php

declare(strict_types=1);

namespace App\Controller;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 运行时自检入口（`GET /doctor`）。
 *
 * 默认只回环境信息（要被健康检查轮询，必须便宜）；`?aot=1` 才额外跑一次
 * AOT 语言级探针 —— 同一段代码在 Zend 与 `.bin` 里语义是否一致，只有
 * 二进制里跑才知道，门禁用它判定「解释器绿、编译产物走样」。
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
            // T2：entrypoint 写的副本状态（4/4 还是 3/4、补位过几次）。单进程直跑时为 null。
            'workers' => \Support\WorkerStatus::read(),
        ];

        if ($request->queryParam('aot', '') === '1') {
            $payload['aot'] = \Support\AotCompat::summarize(\Support\AotCompat::run());
        }

        return Response::json($payload);
    }
}
