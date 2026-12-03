<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Cache\RedisStore;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Exception\RedisException;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Redis\RedisPool;

/**
 * RedisStore 集成用例：真连 compose 里的 `redis` 容器（宿主机 16379）。
 *
 * 重点验两件其他存储做不到的事：
 * 1. `increment()` 落到 `INCRBY`——并发下不会像文件存储那样读-改-写丢计数；
 * 2. `clear()` 只清本存储前缀，不误删同实例里别的业务键（用裸键反证）。
 *
 * 连不上自动跳过（本地/CI 没起 Redis 时不该红）。
 */
final class RedisStoreTest extends TestCase
{
    private const DEFAULT_HOST = '127.0.0.1';
    private const DEFAULT_PORT = '16379';
    private const PREFIX = 'typephp:cachetest:';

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
        $this->store->clear();
        Redis::command('del', ['outside:keep']);
    }

    protected function tearDown(): void
    {
        if (isset($this->store)) {
            $this->store->clear();
        }
        Redis::command('del', ['outside:keep']);
        putenv('TYPEPHP_SKELETON_REDIS_HOST');
        putenv('TYPEPHP_SKELETON_REDIS_PORT');
        putenv('TYPEPHP_SKELETON_REDIS_KEY_PREFIX');
        Repository::reset();
        RedisPool::reset();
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

    public function testRoundTripsEverySupportedType(): void
    {
        $this->store->set('int', 42);
        $this->store->set('float', 1.0);
        $this->store->set('true', true);
        $this->store->set('false', false);
        $this->store->set('null', null);
        $this->store->set('string', '中文 b:1 a:[] 123');
        $this->store->set('array', ['a' => 1, 'b' => ['c' => 1.5], 'e' => '中文']);

        self::assertSame(42, $this->store->get('int'));
        self::assertSame(1.0, $this->store->get('float'));
        self::assertTrue($this->store->get('true'));
        self::assertFalse($this->store->get('false'));
        self::assertNull($this->store->get('null'));
        self::assertSame('fallback', $this->store->get('absent', 'fallback'));
        self::assertSame('中文 b:1 a:[] 123', $this->store->get('string'));
        self::assertSame(['a' => 1, 'b' => ['c' => 1.5], 'e' => '中文'], $this->store->get('array'));
    }

    public function testIncrementHitsIncrby(): void
    {
        self::assertSame(5, $this->store->increment('n', 5));
        self::assertSame(6, $this->store->increment('n'));
        self::assertSame(4, $this->store->decrement('n', 2));

        // 存的是裸十进制整数：直接再 INCRBY 一次也应得到 5，证明没有 JSON 包裹
        self::assertSame(5, Redis::incr(self::PREFIX . 'n'));
    }

    public function testIncrementOnNonIntegerOverwrites(): void
    {
        $this->store->set('mixed', 'abc');

        self::assertSame(3, $this->store->increment('mixed', 3));
        self::assertSame(3, $this->store->get('mixed'));
    }

    /**
     * 只有「值不是整数」才回退成 SET；键本身是 hash/list 时继续抛，
     * 不能因为少了一次 GET 就把结构型键悄悄覆盖成字符串。
     */
    public function testIncrementOnWrongTypeThrows(): void
    {
        Redis::command('hset', [self::PREFIX . 'h', 'f', 'v']);

        $this->expectException(RedisException::class);

        try {
            $this->store->increment('h');
        } finally {
            Redis::command('del', [self::PREFIX . 'h']);
        }
    }

    public function testTtlIsApplied(): void
    {
        self::assertTrue($this->store->set('ttl', 'v', 30));
        self::assertSame('v', $this->store->get('ttl'));
        self::assertGreaterThan(0, Redis::ttl(self::PREFIX . 'ttl'));
    }

    public function testDeleteAndHas(): void
    {
        $this->store->set('k', 'v');

        self::assertTrue($this->store->has('k'));
        self::assertTrue($this->store->delete('k'));
        self::assertFalse($this->store->delete('k'));
        self::assertFalse($this->store->has('k'));
    }

    public function testClearOnlyTouchesOwnPrefix(): void
    {
        Redis::command('set', ['outside:keep', 'v']);
        $this->store->set('a', 1);
        $this->store->set('b', 2);

        self::assertTrue($this->store->clear());

        self::assertFalse($this->store->has('a'));
        self::assertFalse($this->store->has('b'));
        self::assertSame('v', Redis::command('get', ['outside:keep']));
    }
}
