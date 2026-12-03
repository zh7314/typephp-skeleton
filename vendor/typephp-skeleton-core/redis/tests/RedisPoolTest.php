<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\RedisConnection;
use TypePhpSkeleton\Redis\RedisPool;

/**
 * Redis 池生命周期用例：与 `Database\Tests\ConnectionPoolTest` 同构。
 *
 * 为什么 Redis 也要探活：Redis 重启、主从切换、中间代理断开都会让池里的连接变成死连接，
 * 而 RESP 是一问一答，第一条命令就会收到 EOF；配置了超时的话要白等好几秒。
 *
 * 池只在协程里生效，用例包在 `Swoole\Coroutine\run()`；连不上时跳过。
 */
final class RedisPoolTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('连接池只在协程里生效，需要 swoole 扩展');
        }
        putenv('TYPEPHP_SKELETON_REDIS_HOST=' . self::redisHost());
        putenv('TYPEPHP_SKELETON_REDIS_PORT=' . self::redisPort());
        // 探活阈值 0 = 每次借出都 PING
        putenv('TYPEPHP_SKELETON_REDIS_POOL_PROBE_SECONDS=0');
        Repository::reset();
        RedisPool::reset();

        try {
            $probe = new RedisConnection(self::redisHost(), (int) self::redisPort(), '', 0, 2.0);
            $probe->connect();
            $probe->close();
        } catch (\Throwable $e) {
            self::markTestSkipped('redis 不可达：' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        putenv('TYPEPHP_SKELETON_REDIS_HOST');
        putenv('TYPEPHP_SKELETON_REDIS_PORT');
        putenv('TYPEPHP_SKELETON_REDIS_POOL_PROBE_SECONDS');
        putenv('TYPEPHP_SKELETON_REDIS_POOL_MIN');
        putenv('TYPEPHP_SKELETON_REDIS_POOL_MAX');
        putenv('TYPEPHP_SKELETON_REDIS_POOL_MAX_IDLE_SECONDS');
        Repository::reset();
        RedisPool::reset();
    }

    private static function redisHost(): string
    {
        $host = getenv('TYPEPHP_SKELETON_TEST_REDIS_HOST');

        return is_string($host) && $host !== '' ? $host : '127.0.0.1';
    }

    private static function redisPort(): string
    {
        $port = getenv('TYPEPHP_SKELETON_TEST_REDIS_PORT');

        return is_string($port) && $port !== '' ? $port : '16379';
    }

    /** 走一条**池外**的裸连接：用来杀池里的连接，自己不能被杀 */
    private function rawConnection(): RedisConnection
    {
        $conn = new RedisConnection(self::redisHost(), (int) self::redisPort(), '', 0, 2.0);
        $conn->connect();

        return $conn;
    }

    public function testDeadConnectionIsReplacedOnBorrow(): void
    {
        // 池压到只剩一条：保证借出的就是被杀掉的那条（预建 2 条时队列头部是另一条）
        putenv('TYPEPHP_SKELETON_REDIS_POOL_MIN=0');
        putenv('TYPEPHP_SKELETON_REDIS_POOL_MAX=1');
        Repository::reset();
        RedisPool::reset();

        \Swoole\Coroutine\run(function (): void {
            $pool = RedisPool::instance();

            $conn = $pool->get();
            $clientId = (int) $conn->command('client', ['id']);
            $pool->put($conn);

            // 服务端踢掉这条连接（等价于 redis 重启 / 主从切换 / 代理掐链）
            $killer = $this->rawConnection();
            $killer->command('client', ['kill', 'id', (string) $clientId]);
            $killer->close();

            // 借出时探活应发现它已死，就地换一条——调用方拿到的连接直接可用
            $fresh = $pool->get();
            self::assertTrue($fresh->ping());
            self::assertGreaterThanOrEqual(1, $pool->stats()['replaced']);

            $pool->put($fresh);
        });
    }

    public function testSweepClosesIdleConnectionsDownToMin(): void
    {
        putenv('TYPEPHP_SKELETON_REDIS_POOL_MIN=0');
        putenv('TYPEPHP_SKELETON_REDIS_POOL_MAX=4');
        putenv('TYPEPHP_SKELETON_REDIS_POOL_MAX_IDLE_SECONDS=0');
        Repository::reset();
        RedisPool::reset();

        \Swoole\Coroutine\run(function (): void {
            $pool = RedisPool::instance();

            $a = $pool->get();
            $b = $pool->get();
            $c = $pool->get();
            $pool->put($a);
            $pool->put($b);
            $pool->put($c);
            self::assertSame(3, $pool->stats()['idle']);

            \Swoole\Coroutine::sleep(0.01);
            self::assertSame(3, $pool->sweep());
            self::assertSame(0, $pool->stats()['total']);
        });
    }
}
