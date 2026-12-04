<?php

declare(strict_types=1);

/**
 * TypePHP bin 模式入口。
 *
 * TypePHP 约束：
 * - 全局作用域只允许声明，可执行代码必须位于函数/方法内；
 * - bin 模式必须定义全局 main()，签名仅允许 () 或 (int $argc, array $argv)，返回 void；
 * - 恒开严格类型（strict_types=1 无需声明，写上仅为 IDE 兼容）。
 *
 * 编译：tpc project.yml -O2 -o typephp-skeleton
 * 运行：./typephp-skeleton
 */
use TypePhpSkeleton\Kernel\Kernel;

function main(int $argc, array $argv): void
{
    // 运行形态已改为「源码 + 线程模式」，入口在 docker/thread/server.php，不再经过这个二进制。
    // 这里只保留 master 原型分支给 tpc 编译产物做 A/B，其余交给 kernel。
    $mode = getenv('TYPEPHP_SERVER_MODE');
    if (($argv[1] ?? '') === 'serve' && $mode === 'master') {
        \App\Server\MasterHttpServer::run();

        return;
    }
    Kernel::main($argc, $argv);
}
