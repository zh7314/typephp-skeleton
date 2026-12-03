<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Exception\RedisException;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Redis\RedisPool;

/**
 * Redis 客户端集成用例：真连 compose 里的 `redis` 容器（宿主机 16379）。
 *
 * 本机 CLI 没有 swoole 扩展，走的是 `stream_socket_client` 分支——正好覆盖
 * 「非协程环境也能用」这条路径；二进制里走的是 `Swoole\Coroutine\Client`，由 `/api/test/redis` 覆盖。
 *
 * 连不上自动跳过（CI 里没起 Redis 时不该红）。
 */
final class RedisIntegrationTest extends TestCase
{
    /**
     * 默认值对应宿主机映射端口；在 compose 网络内的容器里跑时用环境变量指到
     * `redis:6379`（`TYPEPHP_SKELETON_TEST_REDIS_HOST=redis`），否则 127.0.0.1:16379 连不上。
     */
    private const DEFAULT_HOST = '127.0.0.1';
    private const DEFAULT_PORT = '16379';
    private const PREFIX = 'typephp:test:';

    protected function setUp(): void
    {
        putenv('TYPEPHP_SKELETON_REDIS_HOST=' . self::redisHost());
        putenv('TYPEPHP_SKELETON_REDIS_PORT=' . self::redisPort());
        putenv('TYPEPHP_SKELETON_REDIS_KEY_PREFIX=' . self::PREFIX);
        Repository::reset();
        RedisPool::reset();

        try {
            Redis::ping();
        } catch (RedisException $e) {
            self::markTestSkipped('redis 不可达：' . $e->getMessage());
        }
        Redis::del(['k', 'n', 'h', 'l', 's']);
        // testKeyPrefixIsApplied 断言「裸键 k 在服务端不存在」，这里用 raw command 清一次裸键
        Redis::command('del', ['k']);
    }

    protected function tearDown(): void
    {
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

    public function testSetGetWithTtl(): void
    {
        self::assertTrue(Redis::set('k', 'v1', 60));
        self::assertSame('v1', Redis::get('k'));

        $ttl = Redis::ttl('k');
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(60, $ttl);
    }

    public function testMissingKeyReturnsNull(): void
    {
        self::assertNull(Redis::get('nope'));
        self::assertFalse(Redis::exists('nope'));
        self::assertSame(-2, Redis::ttl('nope'));
    }

    public function testKeyPrefixIsApplied(): void
    {
        Redis::set('k', 'v');
        // 裸键（不加前缀）在服务端应该是空的——证明门面确实加了前缀
        self::assertNull(Redis::command('get', ['k']));
        self::assertSame('v', Redis::command('get', [self::PREFIX . 'k']));
    }

    public function testIncrDecr(): void
    {
        self::assertSame(1, Redis::incr('n'));
        self::assertSame(4, Redis::incr('n', 3));
        self::assertSame(3, Redis::decr('n'));
        self::assertSame('3', Redis::get('n'));
    }

    public function testHashRoundTrip(): void
    {
        self::assertSame(2, Redis::hSet('h', ['a' => '1', 'b' => '2']));
        self::assertSame('1', Redis::hGet('h', 'a'));
        self::assertSame(['a' => '1', 'b' => '2'], Redis::hGetAll('h'));
        self::assertSame(1, Redis::hDel('h', 'a'));
        self::assertNull(Redis::hGet('h', 'a'));
    }

    public function testListRoundTrip(): void
    {
        self::assertSame(2, Redis::rPush('l', ['a', 'b']));
        // RPUSH/LPUSH 的返回值是「操作后列表长度」，不是本次入队个数
        self::assertSame(3, Redis::lPush('l', ['z']));
        self::assertSame(['z', 'a', 'b'], Redis::lRange('l'));
        self::assertSame(3, Redis::lLen('l'));
        self::assertSame('z', Redis::lPop('l'));
    }

    public function testSetRoundTrip(): void
    {
        self::assertSame(2, Redis::sAdd('s', ['x', 'y']));
        self::assertTrue(Redis::sIsMember('s', 'x'));
        $members = Redis::sMembers('s');
        sort($members);
        self::assertSame(['x', 'y'], $members);
    }

    public function testErrorReplyThrows(): void
    {
        // 先把这个键写成字符串（用 raw command 才能精确控制键名），再 INCR，服务端会回 -ERR
        Redis::command('set', [self::PREFIX . 'err', 'abc']);
        $this->expectException(RedisException::class);
        Redis::command('incr', [self::PREFIX . 'err']);
    }

    public function testEvalScriptRunsInOneRoundTripWithPrefixedKeys(): void
    {
        $reply = Redis::evalScript(
            "redis.call('SET', KEYS[1], ARGV[1]) return {redis.call('GET', KEYS[1]), redis.call('TTL', KEYS[1])}",
            ['k'],
            ['v-eval']
        );

        self::assertIsArray($reply);
        self::assertSame('v-eval', $reply[0]);
        self::assertSame(-1, $reply[1]);
        // 脚本里的键同样过前缀：裸键为空，带前缀的键才是刚写入的值
        self::assertNull(Redis::command('get', ['k']));
        self::assertSame('v-eval', Redis::command('get', [self::PREFIX . 'k']));
    }

    public function testEvalScriptPropagatesRedisErrors(): void
    {
        // 脚本里对字符串键做 INCR：错误必须冒到 PHP 层，不能被吞成 null
        Redis::command('set', [self::PREFIX . 'err', 'abc']);

        $this->expectException(RedisException::class);
        Redis::evalScript("return redis.call('INCR', KEYS[1])", ['err']);
    }

    public function testPoolStatsVisible(): void
    {
        Redis::ping();
        $stats = Redis::stats();
        self::assertSame(self::redisHost(), $stats['host']);
        self::assertSame((int) self::redisPort(), $stats['port']);
        self::assertArrayHasKey('borrowed', $stats);
    }
}
