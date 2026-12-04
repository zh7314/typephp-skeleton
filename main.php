<?php

declare(strict_types=1);

/**
 * TypePHP bin 模式入口（tpc 编译进 AOT 二进制）。
 *
 * TypePHP 约束：
 * - 全局作用域只允许声明，可执行代码必须位于函数/方法内；
 * - bin 模式必须定义全局 main()，签名仅允许 () 或 (int $argc, array $argv)，返回 void；
 * - 恒开严格类型（strict_types=1 无需声明，写上仅为 IDE 兼容）。
 *
 * 编译：docker compose --profile aot run --rm dist     → dist/typephp-app
 * 运行：./typephp-app serve
 *
 * 进程形态只有 master/worker：Swoole 自己 fork worker，分派在 `Kernel::serve()`。
 */
use TypePhpSkeleton\Kernel\Kernel;

function main(int $argc, array $argv): void
{
    Kernel::main($argc, $argv);
}
