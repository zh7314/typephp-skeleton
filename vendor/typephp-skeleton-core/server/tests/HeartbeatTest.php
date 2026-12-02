<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Server\Heartbeat;

/**
 * D2/D5 心跳计时（偏差 D 修复）：纯算术，注入时钟单测。
 */
final class HeartbeatTest extends TestCase
{
    public function testFreshHeartbeatIsNotDue(): void
    {
        $heartbeat = new Heartbeat(15.0, 1000.0);

        self::assertSame(15.0, $heartbeat->interval());
        self::assertSame(0.0, $heartbeat->idleFor(1000.0));
        self::assertFalse($heartbeat->due(1000.0));
    }

    public function testDueAtExactIntervalBoundary(): void
    {
        $heartbeat = new Heartbeat(15.0, 1000.0);

        self::assertFalse($heartbeat->due(1014.999));
        self::assertTrue($heartbeat->due(1015.0));
        self::assertTrue($heartbeat->due(1300.0));
        self::assertSame(300.0, $heartbeat->idleFor(1300.0));
    }

    public function testTouchResetsClock(): void
    {
        $heartbeat = new Heartbeat(10.0, 0.0);
        self::assertTrue($heartbeat->due(12.0));

        $heartbeat->touch(12.0);
        self::assertSame(0.0, $heartbeat->idleFor(12.0));
        self::assertFalse($heartbeat->due(20.0));
        self::assertTrue($heartbeat->due(22.0));
    }

    public function testRejectsNonPositiveInterval(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Heartbeat(0.0, 0.0);
    }
}
