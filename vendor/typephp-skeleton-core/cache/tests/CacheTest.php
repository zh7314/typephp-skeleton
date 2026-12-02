<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Cache\ArrayStore;
use TypePhpSkeleton\Cache\Cache;
use TypePhpSkeleton\Cache\Exception\CacheException;
use TypePhpSkeleton\Config\Repository;

/**
 * 门面单测：存储解析顺序（显式名 > `cache.store` 配置 > 环境变量覆盖）、实例复用、非法名字。
 *
 * 不碰 Redis/文件落盘：默认存储通过环境变量指到 `array`，用例跑完不留垃圾。
 */
final class CacheTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('TYPEPHP_SKELETON_CACHE_STORE=array');
        Repository::reset();
        Cache::reset();
    }

    protected function tearDown(): void
    {
        putenv('TYPEPHP_SKELETON_CACHE_STORE');
        Repository::reset();
        Cache::reset();
    }

    public function testResolvesDefaultStoreFromConfig(): void
    {
        $store = Cache::store();

        self::assertInstanceOf(ArrayStore::class, $store);
        self::assertTrue($store->set('k', 'v'));
        self::assertSame('v', $store->get('k'));
    }

    public function testSameStoreInstanceIsReused(): void
    {
        self::assertSame(Cache::store('array'), Cache::store('array'));
        self::assertSame(['array'], Cache::stores());
    }

    public function testForgetAndResetDropInstances(): void
    {
        $first = Cache::store('array');
        Cache::forget('array');

        self::assertNotSame($first, Cache::store('array'));

        Cache::reset();
        self::assertSame([], Cache::stores());
    }

    public function testUnknownStoreIsRejected(): void
    {
        $this->expectException(CacheException::class);
        Cache::store('memcached');
    }
}
