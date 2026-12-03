<?php

declare(strict_types=1);

namespace Config;

/**
 * Redis 连接配置（C1）。
 *
 * 与 `Config\Database` 同一套思路：**类常量**而不是 return 数组——bin 模式下全局作用域
 * 不允许可执行语句，`return [...]` 编不过；常量在编译期直接折叠成字面量。
 *
 * 关于 `HOST`：容器内用服务名 `redis`，本机 CLI（PHPUnit / ab 之外的手工验证）用 `127.0.0.1`，
 * 两者靠 `TYPEPHP_SKELETON_REDIS_HOST` 覆盖，不在代码里判断环境。
 */
final class Redis
{
    public const HOST = 'redis';

    public const PORT = 6379;

    /** 空串 = 不发送 AUTH（compose 里的 redis 没开 requirepass） */
    public const PASSWORD = '';

    public const DATABASE = 0;

    /** 建连 + 单条命令等待上限（秒）；Redis 是本机内网服务，2 秒已经足够宽松 */
    public const TIMEOUT = 2;

    public const POOL_MIN = 2;

    public const POOL_MAX = 16;

    /** 空闲连接探活阈值（秒）：空闲超过它才 `PING` 一次，见 `Config\Database::POOL_PROBE_SECONDS` */
    public const POOL_PROBE_SECONDS = 30;

    /** 空闲连接最长保留（秒）：超时且池高于 `POOL_MIN` 就关掉，收缩回下界 */
    public const POOL_MAX_IDLE_SECONDS = 120;

    /** 键前缀，便于同实例多项目隔离（空串 = 不加前缀） */
    public const KEY_PREFIX = '';
}
