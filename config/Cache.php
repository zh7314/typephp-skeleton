<?php

declare(strict_types=1);

namespace Config;

/**
 * 缓存配置（C2）。
 *
 * 与 `Config\Database` / `Config\Redis` 同一套写法：**类常量**，bin 模式全局作用域不允许
 * 可执行语句，`return [...]` 编不过；常量在编译期折叠成字面量。
 *
 * 默认用 `file`：开发机没起 Redis 也能跑通后台缓存；容器内把
 * `TYPEPHP_SKELETON_CACHE_STORE=redis` 打开即可多实例共享。
 */
final class Cache
{
    /** 默认存储：array / file / redis */
    public const STORE = 'file';

    /** 文件存储目录（相对运行根；容器内 runtime/ 已由镜像保证可写） */
    public const PATH = 'runtime/cache';

    /** 键前缀：同一 Redis 实例多项目共用时靠它隔离（空串 = 不加） */
    public const PREFIX = 'cache:';
}
