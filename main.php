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
    // 路线二原型开关：TYPEPHP_SERVER_MODE=master 时走 Swoole 主从监听器（App\Server\MasterHttpServer），
    // 默认仍走 kernel 的协程版 serve。两者并存便于 A/B 压测，容器入口不变。
    $mode = getenv('TYPEPHP_SERVER_MODE');
    if (($argv[1] ?? '') === 'serve' && $mode === 'master') {
        \App\Server\MasterHttpServer::run();
        return;
    }
    if (($argv[1] ?? '') === 'serve' && $mode === 'thread') {
        \App\Server\ThreadHttpServer::run();
        return;
    }
    Kernel::main($argc, $argv);
}
