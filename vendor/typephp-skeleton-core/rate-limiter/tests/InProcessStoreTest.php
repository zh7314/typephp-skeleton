<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\RateLimiter\InProcessStore;
use TypePhpSkeleton\RateLimiter\Tests\Fixtures\FrozenInProcessStore;

/**
 * 进程内计数：窗口、过期、peek 不计数、clear。
 */
final class InProcessStoreTest extends TestCase
{
    public function testHitIncrementsAndReportsTtl(): void
    {
        $store = new FrozenInProcessStore();

        self::assertSame(['count' => 1, 'ttl' => 10], $store->hit('k', 10));
        self::assertSame(['count' => 2, 'ttl' => 10], $store->hit('k', 10));
        self::assertSame(['count' => 3, 'ttl' => 10], $store->hit('k', 10));
    }

    public function testWindowExpiresAfterDeadline(): void
    {
        $store = new FrozenInProcessStore();
        $store->hit('k', 5);
        self::assertSame(1, $store->peek('k')['count']);

        $store->now += 5; // 到点即新窗口
        self::assertSame(['count' => 0, 'ttl' => 0], $store->peek('k'));

        self::assertSame(1, $store->hit('k', 5)['count']);
    }

    public function testPeekDoesNotIncrement(): void
    {
        $store = new FrozenInProcessStore();
        $store->hit('k', 5);

        self::assertSame(1, $store->peek('k')['count']);
        self::assertSame(1, $store->peek('k')['count']);
    }

    public function testClearRemovesBucket(): void
    {
        $store = new InProcessStore();
        $store->hit('k', 5);
        $store->clear('k');

        self::assertSame(0, $store->peek('k')['count']);
    }
}
