<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Config\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Registry;
use TypePhpSkeleton\Config\Repository;

final class RepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        Repository::reset();
        Repository::setLogger(null);
    }

    protected function tearDown(): void
    {
        foreach (array_keys(Repository::all()) as $key) {
            putenv(Repository::envName($key));
        }
        Repository::reset();
    }

    public function testReadsScalarConstants(): void
    {
        self::assertFalse(Repository::get('app.debug'));
        self::assertSame('Asia/Shanghai', Repository::get('app.timezone'));
        self::assertSame(8080, Repository::get('server.listen_port'));
        self::assertSame(8192, Repository::get('log.flush_bytes'));
        self::assertSame(4, Repository::get('database.pool_min'));
    }

    public function testReadsArrayConstant(): void
    {
        $servers = Repository::get('database.servers');
        self::assertIsArray($servers);
        self::assertSame('mysql80', $servers[1]['host']);
        self::assertSame('utf8mb4_general_ci', $servers[2]['collation']);
    }

    public function testHasAndAll(): void
    {
        self::assertTrue(Repository::has('app.name'));
        self::assertFalse(Repository::has('app.nope'));
        // 键数不再写死：每加一个配置类都会变，写死只会让「加配置」连带修测试。
        // 真正的约束是「Registry 表里的键一个不少地出现在 Repository::all()」。
        self::assertCount(count(Registry::providers()), Repository::all());
        self::assertTrue(Repository::has('cache.store'));
        self::assertTrue(Repository::has('redis.host'));
    }

    public function testUnknownKeyReturnsDefaultAndRecordsMiss(): void
    {
        self::assertSame('fallback', Repository::get('app.nope', 'fallback'));
        self::assertNull(Repository::get('app.nope'));
        self::assertSame(['app.nope', 'app.nope'], Repository::misses());
        self::assertFalse(Repository::has('app.nope'));
    }

    public function testEnvOverrideIsAppliedOnceAndCached(): void
    {
        putenv('TYPEPHP_SKELETON_SERVER_WORKER_COUNT=16');
        Repository::reset();

        self::assertSame(16, Repository::get('server.worker_count'));

        // 缓存后改环境变量不影响已算出的值（进程级快照）
        putenv('TYPEPHP_SKELETON_SERVER_WORKER_COUNT=32');
        self::assertSame(16, Repository::get('server.worker_count'));

        Repository::reset();
        self::assertSame(32, Repository::get('server.worker_count'));
    }

    public function testEnvNameMapping(): void
    {
        self::assertSame('TYPEPHP_SKELETON_APP_DEBUG', Repository::envName('app.debug'));
        self::assertSame('TYPEPHP_SKELETON_LOG_HTTP_ACCESS_LOG', Repository::envName('log.http_access_log'));
    }

    public function testMissWarnsOncePerProcess(): void
    {
        $logger = new RecorderLogger();
        Repository::setLogger($logger);

        Repository::get('app.typo');
        Repository::get('app.typo2');

        self::assertCount(1, $logger->records, '同一进程只告警一次，避免热路径刷日志');
        self::assertSame('app.typo', $logger->records[0]['context']['key']);
        self::assertCount(2, Repository::misses());
    }
}
