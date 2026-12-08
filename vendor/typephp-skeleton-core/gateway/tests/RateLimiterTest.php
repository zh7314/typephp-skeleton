<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Gateway\RateLimiter;

final class RateLimiterTest extends TestCase
{
    public function testBurstIsCappedWithinWindow(): void
    {
        $limiter = new RateLimiter(3, 10.0);

        self::assertTrue($limiter->allow('fd:1', 100.0));
        self::assertTrue($limiter->allow('fd:1', 100.1));
        self::assertTrue($limiter->allow('fd:1', 100.2));
        self::assertFalse($limiter->allow('fd:1', 100.3));
        self::assertFalse($limiter->allow('fd:1', 109.9));
    }

    public function testWindowResetsAfterExpiry(): void
    {
        $limiter = new RateLimiter(2, 5.0);

        self::assertTrue($limiter->allow('fd:1', 0.0));
        self::assertTrue($limiter->allow('fd:1', 1.0));
        self::assertFalse($limiter->allow('fd:1', 4.9));
        self::assertTrue($limiter->allow('fd:1', 5.0));
        self::assertTrue($limiter->allow('fd:1', 5.1));
        self::assertFalse($limiter->allow('fd:1', 5.2));
    }

    public function testKeysAreIndependent(): void
    {
        $limiter = new RateLimiter(1, 5.0);

        self::assertTrue($limiter->allow('fd:1', 10.0));
        self::assertFalse($limiter->allow('fd:1', 10.1));
        self::assertTrue($limiter->allow('fd:2', 10.2));
    }

    public function testForgetDropsBucket(): void
    {
        $limiter = new RateLimiter(1, 60.0);

        self::assertTrue($limiter->allow('fd:1', 10.0));
        self::assertFalse($limiter->allow('fd:1', 10.1));
        self::assertSame(1, $limiter->size());

        $limiter->forget('fd:1');
        self::assertSame(0, $limiter->size());
        self::assertTrue($limiter->allow('fd:1', 10.2));
    }

    public function testNonPositiveLimitDisablesLimiter(): void
    {
        $limiter = new RateLimiter(0, 1.0);

        for ($i = 0; $i < 100; $i++) {
            self::assertTrue($limiter->allow('fd:1', 10.0));
        }
        self::assertSame(0, $limiter->size());
    }
}
