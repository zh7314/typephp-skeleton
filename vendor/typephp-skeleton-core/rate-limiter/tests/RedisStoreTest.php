<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\RateLimiter\RateLimiter;
use TypePhpSkeleton\RateLimiter\RedisStore;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Redis\RedisException;
use TypePhpSkeleton\Redis\RedisPool;

/**
 * Redis 限流存储（集成）：计数、拒绝、清零；连不上自动跳过。
 */
final class RedisStoreTest extends TestCase
{
    private const DEFAULT_HOST = '127.0.0.1';
    private const DEFAULT_PORT = '16379';
    private const PREFIX = 'typephp:ratelimit:test:';

    private RedisStore $store;

    protected function setUp(): void
    {
        putenv('TYPEPHP_SKELETON_REDIS_HOST=' . self::redisHost());
        putenv('TYPEPHP_SKELETON_REDIS_PORT=' . self::redisPort());
        putenv('TYPEPHP_SKELETON_REDIS_KEY_PREFIX=');
        Repository::reset();
        RedisPool::reset();

        try {
            Redis::ping();
        } catch (RedisException $e) {
            self::markTestSkipped('redis 不可达：' . $e->getMessage());
        }

        $this->store = new RedisStore(self::PREFIX);
        $this->store->clear('k');
        $this->store->clear('other');
    }

    protected function tearDown(): void
    {
        if (isset($this->store)) {
            $this->store->clear('k');
            $this->store->clear('other');
        }
        putenv('TYPEPHP_SKELETON_REDIS_HOST');
        putenv('TYPEPHP_SKELETON_REDIS_PORT');
        putenv('TYPEPHP_SKELETON_REDIS_KEY_PREFIX');
        Repository::reset();
        RedisPool::reset();
    }

    public function testHitCountsAndSetsTtl(): void
    {
        self::assertSame(1, $this->store->hit('k', 30)['count']);
        self::assertSame(2, $this->store->hit('k', 30)['count']);
        self::assertGreaterThan(0, $this->store->hit('k', 30)['ttl']);
    }

    public function testPeekReadsWithoutIncrementing(): void
    {
        $this->store->hit('k', 30);

        self::assertSame(1, $this->store->peek('k')['count']);
        self::assertSame(1, $this->store->peek('k')['count']);
    }

    public function testHitReturnsWindowTtlOnFirstHit(): void
    {
        $hit = $this->store->hit('k', 30);

        self::assertSame(1, $hit['count']);
        // 首次 hit 就在同一次往返里补了 TTL，不必等第二次请求
        self::assertGreaterThan(0, $hit['ttl']);
        self::assertLessThanOrEqual(30, $hit['ttl']);
        self::assertGreaterThan(0, Redis::command('ttl', [self::PREFIX . 'k']));
    }

    public function testHitRepairsKeyWithoutTtl(): void
    {
        // 模拟「旧版本 INCR 之后进程挂了」留下的无 TTL 键：新实现必须顺手补回窗口
        Redis::command('set', [self::PREFIX . 'k', '5']);

        $hit = $this->store->hit('k', 30);

        self::assertSame(6, $hit['count']);
        self::assertGreaterThan(0, $hit['ttl']);
        self::assertGreaterThan(0, Redis::command('ttl', [self::PREFIX . 'k']));
    }

    public function testPeekOnMissingKeyIsZero(): void
    {
        self::assertSame(['count' => 0, 'ttl' => 0], $this->store->peek('absent'));
    }

    public function testLimiterDeniesAfterLimitInRedis(): void
    {
        $limiter = new RateLimiter($this->store, 2, 30, '');
        self::assertTrue($limiter->attempt('k')->allowed);
        self::assertTrue($limiter->attempt('k')->allowed);

        $denied = $limiter->attempt('k');
        self::assertFalse($denied->allowed);
        self::assertSame(3, $denied->count);
        self::assertGreaterThan(0, $denied->retryAfter);
    }

    private static function redisHost(): string
    {
        $host = getenv('TYPEPHP_SKELETON_TEST_REDIS_HOST');

        return is_string($host) && $host !== '' ? $host : self::DEFAULT_HOST;
    }

    private static function redisPort(): string
    {
        $port = getenv('TYPEPHP_SKELETON_TEST_REDIS_PORT');

        return is_string($port) && $port !== '' ? $port : self::DEFAULT_PORT;
    }
}
