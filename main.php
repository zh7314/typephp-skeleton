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
    Kernel::main($argc, $argv);
}
