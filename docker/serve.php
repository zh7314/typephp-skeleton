<?php

declare(strict_types=1);

/**
 * 服务入口（容器 PID 1 起的就是它）。
 *
 * 进程形态只有一种：Swoole master/worker（master 只 accept，业务在 N 个 worker 里跑）。
 * 形态分派与参数在 `Kernel::serve()` → `App\Server\MasterHttpServer::run()`。
 */

require __DIR__ . '/../vendor/autoload.php';

\TypePhpSkeleton\Kernel\Kernel::main(2, ['serve-entry', 'serve']);
