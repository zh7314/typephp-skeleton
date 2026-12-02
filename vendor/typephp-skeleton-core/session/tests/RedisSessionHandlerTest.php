<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Exception\RedisException;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Redis\RedisPool;
use TypePhpSkeleton\Session\RedisSessionHandler;
use TypePhpSkeleton\Session\Session;

/**
 * RedisSessionHandler 集成用例：真连 compose 里的 redis（宿主机 16379）。
 *
 * 默认值与其它集成用例一致，可用 `TYPEPHP_SKELETON_TEST_REDIS_HOST/PORT` 覆盖；
 * 连不上自动跳过。
 */
final class RedisSessionHandlerTest extends TestCase
{
    private const DEFAULT_HOST = '127.0.0.1';

    private const DEFAULT_PORT = '16379';

    private const PREFIX = 'typephp:sess:';

    private RedisSessionHandler $handler;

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

        $this->handler = new RedisSessionHandler(self::PREFIX, 60);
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

    public function testWriteReadDestroyWithTtl(): void
    {
        $id = Session::newId();

        self::assertSame('', $this->handler->read($id));
        self::assertTrue($this->handler->write($id, '{"a":1}'));
        self::assertSame('{"a":1}', $this->handler->read($id));

        $ttl = Redis::ttl(self::PREFIX . $id);
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(60, $ttl);

        self::assertTrue($this->handler->destroy($id));
        self::assertFalse($this->handler->destroy($id));
        self::assertSame('', $this->handler->read($id));
    }

    public function testRejectsInvalidIds(): void
    {
        self::assertSame('', $this->handler->read('short'));
        self::assertFalse($this->handler->write('short', 'x'));
        self::assertFalse($this->handler->destroy('short'));
    }

    public function testGcIsNoopBecauseRedisExpiresKeys(): void
    {
        self::assertSame(0, $this->handler->gc(60));
    }
}
