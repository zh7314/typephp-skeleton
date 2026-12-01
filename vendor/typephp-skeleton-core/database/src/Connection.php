<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database;

use PDO;

/**
 * PDO 连接管理（bin 骨架期：每 worker 独立连接；协程 spike 通过后升级连接池）。
 *
 * 严格类型 + 静态入口，无全局状态副作用（PDO 实例按 serverId 缓存于静态槽，
 * TypePHP static 属性属于请求级/线程级槽位，ZTS 下天然隔离）。
 */
final class Connection
{
    /** @var array<int, PDO> */
    private static array $instances = [];

    public static function forServer(int $serverId): PDO
    {
        if (isset(self::$instances[$serverId])) {
            return self::$instances[$serverId];
        }
        $server = self::config($serverId);
        $dsn = sprintf(
            'mysql:host=%s;port=%d;charset=%s',
            $server['host'],
            (int) $server['port'],
            $server['charset']
        );
        $pdo = new PDO($dsn, (string) $server['user'], (string) $server['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        self::$instances[$serverId] = $pdo;
        return $pdo;
    }

    /** @return array<string, string|int> */
    private static function config(int $serverId): array
    {
        $servers = \Config\Database::SERVERS;
        return $servers[$serverId] ?? $servers[\Config\Database::DEFAULT_SERVER];
    }
}
