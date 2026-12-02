<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\RateLimiter\RateLimiter;
use TypePhpSkeleton\RateLimiter\Tests\Fixtures\FrozenInProcessStore;

/**
 * 限流判定：放行额度、拒绝与 retryAfter、键隔离、reset、check 只读。
 */
final class RateLimiterTest extends TestCase
{
    private FrozenInProcessStore $store;

    protected function setUp(): void
    {
        $this->store = new FrozenInProcessStore();
    }

    private function limiter(int $limit = 3, int $window = 10): RateLimiter
    {
        return new RateLimiter($this->store, $limit, $window, 'test:');
    }

    public function testAllowsUpToLimitThenDenies(): void
    {
        $limiter = $this->limiter(3);

        $first = $limiter->attempt('ip:1.2.3.4');
        self::assertTrue($first->allowed);
        self::assertSame(2, $first->remaining);
        self::assertSame(0, $first->retryAfter);

        $limiter->attempt('ip:1.2.3.4');
        $third = $limiter->attempt('ip:1.2.3.4');
        self::assertTrue($third->allowed);
        self::assertSame(0, $third->remaining);

        $fourth = $limiter->attempt('ip:1.2.3.4');
        self::assertFalse($fourth->allowed);
        self::assertSame(0, $fourth->remaining);
        self::assertSame(4, $fourth->count);
        self::assertGreaterThan(0, $fourth->retryAfter);
    }

    public function testKeysAreIsolated(): void
    {
        $limiter = $this->limiter(1);

        self::assertTrue($limiter->attempt('a')->allowed);
        self::assertFalse($limiter->attempt('a')->allowed);
        self::assertTrue($limiter->attempt('b')->allowed);
    }

    public function testCheckDoesNotConsumeQuota(): void
    {
        $limiter = $this->limiter(2);

        self::assertTrue($limiter->check('k')->allowed);
        self::assertTrue($limiter->check('k')->allowed);
        self::assertSame(0, $limiter->check('k')->count);

        $limiter->attempt('k');
        self::assertSame(1, $limiter->check('k')->count);
        self::assertSame(1, $limiter->check('k')->remaining);
    }

    public function testResetClearsQuota(): void
    {
        $limiter = $this->limiter(1);
        $limiter->attempt('k');
        self::assertFalse($limiter->attempt('k')->allowed);

        $limiter->reset('k');
        self::assertTrue($limiter->attempt('k')->allowed);
    }

    public function testWindowRolloverRestoresQuota(): void
    {
        $limiter = $this->limiter(1, 10);
        $limiter->attempt('k');
        self::assertFalse($limiter->attempt('k')->allowed);

        $this->store->now += 10;
        self::assertTrue($limiter->attempt('k')->allowed);
    }

    public function testResultToArrayShape(): void
    {
        $array = $this->limiter(2)->attempt('k')->toArray();

        self::assertSame(['allowed', 'limit', 'remaining', 'retry_after', 'reset_at', 'count'], array_keys($array));
        self::assertTrue($array['allowed']);
    }
}
