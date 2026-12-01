<?php

declare(strict_types=1);

namespace Config;

/**
 * 目标 MySQL 服务器 profile（对应 phpMyAdmin 多服务器 config）。
 * 字符集统一 utf8mb4 + utf8mb4_general_ci（兼容 MySQL 5.7/8.0 双代实例）。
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
    ];

    public const DEFAULT_SERVER = 1;

    /** 连接池参数（压测前调大：min 常驻预热、max 决定并发 DB 操作上限） */
    public const POOL_MIN = 4;
    public const POOL_MAX = 32;
    public const TIMEOUT_SECONDS = 5;

    /** 慢查询阈值（毫秒）：超过就写一条 warning 到 sql channel */
    public const SLOW_QUERY_MS = 100;

    /** 是否记录全部 SQL（含快查询）；压测时务必 false，否则日志会成为瓶颈 */
    public const LOG_QUERIES = false;
}
