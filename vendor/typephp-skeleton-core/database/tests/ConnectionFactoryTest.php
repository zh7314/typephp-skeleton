<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;

final class ConnectionFactoryTest extends TestCase
{
    public function testProfileHasExpectedShape(): void
    {
        $profile = ConnectionFactory::profile((int) \Config\Database::DEFAULT_SERVER);

        foreach (['host', 'port', 'user', 'password', 'charset', 'collation'] as $key) {
            self::assertArrayHasKey($key, $profile);
        }
        self::assertNotSame('', (string) $profile['host']);
        self::assertGreaterThan(0, (int) $profile['port']);
        self::assertSame('utf8mb4', (string) $profile['charset']);
        self::assertSame('utf8mb4_general_ci', (string) $profile['collation']);
    }

    public function testUnknownServerFallsBackToDefault(): void
    {
        // 走 Repository 的「生效默认值」而不是常量：E3 双库矩阵会把 default_server 覆盖成 2
        $defaultId = (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1);
        $default = ConnectionFactory::profile($defaultId);
        $unknown = ConnectionFactory::profile(999);

        self::assertSame($default['host'], $unknown['host']);
        self::assertSame($default['port'], $unknown['port']);
    }

    public function testEnvOverrideWins(): void
    {
        $oldHost = getenv('TYPEPHP_DB_HOST');
        $oldPort = getenv('TYPEPHP_DB_PORT');
        putenv('TYPEPHP_DB_HOST=127.0.0.1');
        putenv('TYPEPHP_DB_PORT=33068');
        try {
            $profile = ConnectionFactory::profile((int) \Config\Database::DEFAULT_SERVER);
            self::assertSame('127.0.0.1', $profile['host']);
            self::assertSame(33068, $profile['port']);
        } finally {
            // 还原而不是 unset，避免污染后续 DBIntegrationTest 的进程环境
            putenv($oldHost === false ? 'TYPEPHP_DB_HOST' : 'TYPEPHP_DB_HOST=' . $oldHost);
            putenv($oldPort === false ? 'TYPEPHP_DB_PORT' : 'TYPEPHP_DB_PORT=' . $oldPort);
        }
    }
}
