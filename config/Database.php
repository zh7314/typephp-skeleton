<?php

declare(strict_types=1);

namespace Config;

/**
 * 目标 MySQL 服务器 profile（对应 phpMyAdmin 多服务器 config）。
 * 字符集统一 utf8mb4 + utf8mb4_general_ci（兼容 MySQL 5.7/8.0/8.4/9.x 四代实例）。
 *
 * 关于 9.x：元数据视图（`information_schema`）与 8.0 同构，差异在**连接**层——
 * 9.0 彻底移除了 `mysql_native_password`，老账号/老客户端会 `Plugin 'mysql_native_password' is not loaded`。
 * 因此 9.x 用 `caching_sha2_password`（PDO 8.4 客户端默认支持），比 profile 更重要的是下面这两条。
 */
final class Database
{
    /** @var array<int, array<string, string|int>> */
    public const SERVERS = [
        1 => [
            'name' => 'Local MySQL 8.0',
            'host' => 'mysql80',
            'port' => 3306,
            'user' => 'root',
            'password' => 'root',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_general_ci',
        ],
        2 => [
            'name' => 'Local MySQL 5.7',
            'host' => 'mysql57',
            'port' => 3306,
            'user' => 'root',
            'password' => 'root',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_general_ci',
        ],
        // MySQL 9.x：docker-compose.yml 里同名服务为注释态（镜像需自行拉取）。
        // 9.0 起 mysql_native_password 被移除，账号必须是 caching_sha2_password，否则连不上。
        3 => [
            'name' => 'Local MySQL 9.x',
            'host' => 'mysql90',
            'port' => 3306,
            'user' => 'root',
            'password' => 'root',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_general_ci',
        ],
    ];

    public const DEFAULT_SERVER = 1;

    /**
     * 模型默认库：`Model::$table` 只写表名时由 ORM 补全成 `库.表`。
     *
     * 为什么需要：连接 DSN 不带 dbname（phpMyAdmin 类应用要跨库查），
     * 所以「表属于哪个库」这件事必须由模型自己说清楚。
     */
    public const DEFAULT_DATABASE = 'typephp_test';

    /**
     * 连接池参数（min 常驻预热、max 决定并发 DB 操作上限）。
     *
     * 容量约束：`pool_max × 副本数` 必须给 MySQL 的 `max_connections`（默认 151）留余量。
     * 之前是 32 × 4 = 128，看起来没超，但扩到第 5 个副本就是 160 —— 直接顶爆。
     * 24 × 4 = 96、24 × 5 = 120，都还在安全区；单个请求也不会同时借 24 条连接。
     */
    public const POOL_MIN = 4;
    public const POOL_MAX = 24;
    public const TIMEOUT_SECONDS = 5;

    /** 慢查询阈值（毫秒）：超过就写一条 warning 到 sql channel */
    public const SLOW_QUERY_MS = 100;

    /** 是否记录全部 SQL（含快查询）；压测时务必 false，否则日志会成为瓶颈 */
    public const LOG_QUERIES = false;
}
