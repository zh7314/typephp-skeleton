<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Database\ConnectionPool;

/**
 * 连接池生命周期集成用例：真连 compose 里的 `mysql80` 容器。
 *
 * 覆盖的是 2026-12-03 补的两条能力，它们都是「线上会真出事」的类型：
 * 1. **借出前探活**——MySQL `wait_timeout` 到点后服务端单方面断开，池里的死连接
 *    如果直接借出去，这一次请求必然 500（`MySQL server has gone away`）；
 * 2. **空闲收缩**——池只涨不缩，一次突发建出来的连接会一直挂到进程重启。
 *
 * 池只在协程里生效（非协程走「每次新建」），所以用例整体包在 `Swoole\Coroutine\run()` 里；
 * 没有 swoole 扩展或连不上库时跳过，不在无依赖环境里红。
 */
final class ConnectionPoolTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('连接池只在协程里生效，需要 swoole 扩展');
        }
        putenv('TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER=1');
        // 探活阈值 0 = 每次借出都探活：把「8 小时 wait_timeout」压缩成秒级可验证
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_PROBE_SECONDS=0');
        Repository::reset();
        ConnectionPool::reset();

        try {
            ConnectionFactory::make(1)->query('SELECT 1');
        } catch (\Throwable $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        putenv('TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_PROBE_SECONDS');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MIN');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MAX');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MAX_IDLE_SECONDS');
        Repository::reset();
        ConnectionPool::reset();
    }

    public function testDeadConnectionIsReplacedOnBorrow(): void
    {
        // 把池压到只剩一条连接，才能保证「借出的就是被杀掉的那条」
        // （预建 4 条时先借出的是队列头部那条，被杀的还在队尾，测不出问题）
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MIN=0');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MAX=1');
        Repository::reset();
        ConnectionPool::reset();

        \Swoole\Coroutine\run(function (): void {
            $pool = ConnectionPool::forServer(1);

            $pdo = $pool->get();
            $connectionId = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
            $pool->put($pdo);

            // 模拟服务端单方面断开：wait_timeout 到点、实例重启、中间代理掐链都是这个效果
            ConnectionFactory::make(1)->exec('KILL ' . $connectionId);

            // 借出时探活应发现它已死，并在原地换一条新的——对调用方完全透明
            $fresh = $pool->get();
            self::assertSame(1, (int) $fresh->query('SELECT 1')->fetchColumn());
            self::assertGreaterThanOrEqual(1, $pool->stats()['replaced']);

            $pool->put($fresh);
        });
    }

    public function testSweepClosesIdleConnectionsDownToMin(): void
    {
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MIN=0');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MAX=4');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MAX_IDLE_SECONDS=0');
        Repository::reset();
        ConnectionPool::reset();

        \Swoole\Coroutine\run(function (): void {
            $pool = ConnectionPool::forServer(1);

            // 同时借出 3 条（min=0 且空闲队列为空，全部新建），再一起归还
            $a = $pool->get();
            $b = $pool->get();
            $c = $pool->get();
            $pool->put($a);
            $pool->put($b);
            $pool->put($c);
            self::assertSame(3, $pool->stats()['idle']);
            self::assertSame(3, $pool->stats()['total']);

            \Swoole\Coroutine::sleep(0.01);
            // max_idle=0 → 全部算「空闲过久」；min=0 → 可以一路关到 0
            self::assertSame(3, $pool->sweep());
            self::assertSame(0, $pool->stats()['idle']);
            self::assertSame(0, $pool->stats()['total']);
        });
    }

    public function testSweepNeverGoesBelowMin(): void
    {
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MIN=2');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MAX=4');
        putenv('TYPEPHP_SKELETON_DATABASE_POOL_MAX_IDLE_SECONDS=0');
        Repository::reset();
        ConnectionPool::reset();

        \Swoole\Coroutine\run(function (): void {
            $pool = ConnectionPool::forServer(1);
            // 预建 min=2 条，再额外借两条（共 4 条），全部归还
            $a = $pool->get();
            $b = $pool->get();
            $c = $pool->get();
            $d = $pool->get();
            $pool->put($a);
            $pool->put($b);
            $pool->put($c);
            $pool->put($d);
            self::assertSame(4, $pool->stats()['total']);

            \Swoole\Coroutine::sleep(0.01);
            $closed = $pool->sweep();
            self::assertSame(2, $closed, '只该关到 pool_min，不能把常驻连接也关掉');
            self::assertSame(2, $pool->stats()['total']);
        });
    }
}
