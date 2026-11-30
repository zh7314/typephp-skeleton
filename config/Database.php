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

    /** 连接池参数 */
    public const POOL_MIN = 2;
    public const POOL_MAX = 16;
    public const TIMEOUT_SECONDS = 5;
}
