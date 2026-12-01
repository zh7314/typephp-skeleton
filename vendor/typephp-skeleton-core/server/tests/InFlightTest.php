<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Server\InFlight;

/**
 * 在途计数 + 优雅停机排空的状态机（不依赖 swoole：sleep 实现可注入）。
 */
final class InFlightTest extends TestCase
{
    public function testEnterLeaveKeepsBalance(): void
    {
        $inflight = new InFlight();

        $inflight->enter();
        $inflight->enter();
        self::assertSame(2, $inflight->count());
        self::assertFalse($inflight->isIdle());

        $inflight->leave();
        $inflight->leave();
        self::assertSame(0, $inflight->count());
        self::assertTrue($inflight->isIdle());
    }

    public function testLeaveNeverGoesNegative(): void
    {
        $inflight = new InFlight();
        $inflight->leave();

        self::assertSame(0, $inflight->count());
    }

    public function testDrainFlagIsOneWay(): void
    {
        $inflight = new InFlight();
        self::assertFalse($inflight->isDraining());

        $inflight->beginDrain();
        $inflight->beginDrain();

        self::assertTrue($inflight->isDraining());
    }

    public function testWaitReturnsImmediatelyWhenIdle(): void
    {
        $inflight = new InFlight();
        $slept = 0;

        $ok = $inflight->waitUntilIdle(1.0, static function (float $s) use (&$slept): void {
            $slept++;
        });

        self::assertTrue($ok);
        self::assertSame(0, $slept);
    }

    public function testWaitBlocksUntilInflightLeaves(): void
    {
        $inflight = new InFlight();
        $inflight->enter();
        $calls = 0;

        $ok = $inflight->waitUntilIdle(1.0, static function (float $s) use (&$calls, $inflight): void {
            $calls++;
            if ($calls === 3) {
                $inflight->leave();
            }
        });

        self::assertTrue($ok);
        self::assertSame(3, $calls);
    }

    public function testWaitTimesOutWhenRequestNeverFinishes(): void
    {
        $inflight = new InFlight();
        $inflight->enter();

        $ok = $inflight->waitUntilIdle(0.02, static function (float $s): void {
            usleep(5000);
        });

        self::assertFalse($ok);
        self::assertSame(1, $inflight->count());
    }
}
