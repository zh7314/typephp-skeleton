<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database;

use PDO;
use TypePhpSkeleton\Config\Repository;

/**
 * PDO 连接工厂：按 `database.servers`（经 Repository，含 `TYPEPHP_SKELETON_DATABASE_SERVERS` 覆盖）的 profile 建连。
 *
 * 只负责「造一条连接」，不做缓存、不做池化（池化见 ConnectionPool）。
 */
final class ConnectionFactory
{
    public static function make(int $serverId): PDO
    {
        $server = self::profile($serverId);
        $dsn = sprintf(
            'mysql:host=%s;port=%d;charset=%s',
            (string) $server['host'],
            (int) $server['port'],
            (string) $server['charset']
        );

        return new PDO($dsn, (string) $server['user'], (string) $server['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    }

    /** @return array<string, string|int> */
    public static function profile(int $serverId): array
    {
        $servers = (array) Repository::get('database.servers', []);
        $default = (int) Repository::get('database.default_server', 1);
        $server = $servers[$serverId] ?? $servers[$default] ?? [];

        // 宿主机/CI 覆盖：容器内用 compose DNS（mysql80），本机跑单测时指向 127.0.0.1:33068
        $envHost = getenv('TYPEPHP_DB_HOST');
        if ($envHost !== false && $envHost !== '') {
            $server['host'] = $envHost;
        }
        $envPort = getenv('TYPEPHP_DB_PORT');
        if ($envPort !== false && $envPort !== '') {
            $server['port'] = (int) $envPort;
        }

        return $server;
    }
}
