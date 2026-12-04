<?php

declare(strict_types=1);

/**
 * 源码模式的服务入口（容器 PID 1 用它）。
 *
 * 形态由 `TYPEPHP_SERVER_MODE` 决定：
 * - `master`（默认）：Swoole\Http\Server + worker_num，master 只 accept，业务在 N 个 worker 里跑；
 * - `thread`：Swoole 6 线程模式（每核一线程 + epoll），走 docker/thread/server.php。
 *
 * `coroutine` 已从本项目删除（多副本 supervisor 一并删掉），传进来也按 master 处理。
 */

require __DIR__ . '/../vendor/autoload.php';

$mode = getenv('TYPEPHP_SERVER_MODE');
$mode = ($mode === false || $mode === '') ? 'master' : $mode;

if ($mode === 'thread') {
    require __DIR__ . '/thread/server.php';

    return;
}

// Kernel::main('serve') 内部会做日志/DB logger 的进程级装配，再按 server.mode 分派到 MasterHttpServer
\TypePhpSkeleton\Kernel\Kernel::main(2, ['serve-entry', 'serve']);
