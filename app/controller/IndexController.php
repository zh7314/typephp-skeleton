<?php

declare(strict_types=1);

namespace App\Controller;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

final class IndexController
{
    public function index(Request $request): Response
    {
        return Response::json([
            'app' => (string) \TypePhpSkeleton\Config\Repository::get('app.name', 'TypePhpSkeleton'),
            'version' => (string) \TypePhpSkeleton\Config\Repository::get('app.version', '0.0.0'),
            'message' => 'TypePhpSkeleton API 已就绪（TypePHP AOT 骨架）',
        ]);
    }

    public function doctor(Request $request): Response
    {
        return Response::json([
            'php' => PHP_VERSION,
            'sapi' => php_sapi_name(),
            'pdo_mysql' => extension_loaded('pdo_mysql'),
            'swoole' => extension_loaded('swoole'),
            // T2：entrypoint 写的副本状态（4/4 还是 3/4、补位过几次）。单进程直跑时为 null。
            'workers' => \Support\WorkerStatus::read(),
        ]);
    }
}
