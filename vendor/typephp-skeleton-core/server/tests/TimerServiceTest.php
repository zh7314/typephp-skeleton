<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Server\Timer\TimerService;

/**
 * D4 定时任务：用假时钟直接喂时间，不依赖协程与真实等待。
 */
final class TimerServiceTest extends TestCase
{
    private float $now = 1000.0;

    private int $errorCount = 0;

    /** @var list<array{0: string, 1: string}> */
    private array $failed = [];

    private function service(): TimerService
    {
        $now = &$this->now;
        $this->errorCount = 0;
        $this->failed = [];

        return new TimerService(
            0.05,
            static function () use (&$now): float {
                return $now;
            },
            function (string $name, \Throwable $e): void {
                $this->errorCount++;
                $this->failed[] = [$name, $e->getMessage()];
            },
        );
    }

    public function testTickFiresOnlyWhenDue(): void
    {
        $timer = $this->service();
        $runs = 0;
        $timer->tick('t', 1.0, static function () use (&$runs): void {
            $runs++;
        });

        self::assertSame(0, $timer->runDue());
        $this->now += 1.0;
        self::assertSame(1, $timer->runDue());
        self::assertSame(1, $runs);

        // 同一时刻再刷不会重复触发
        self::assertSame(0, $timer->runDue());
    }

    public function testAfterRunsOnceAndRemovesItself(): void
    {
        $timer = $this->service();
        $runs = 0;
        $timer->after('once', 2.0, static function () use (&$runs): void {
            $runs++;
        });
        self::assertSame(1, $timer->count());

        $this->now += 2.0;
        self::assertSame(1, $timer->runDue());
        self::assertSame(0, $timer->count());
        $this->now += 5.0;
        self::assertSame(0, $timer->runDue());
        self::assertSame(1, $runs);
    }

    public function testCancelPreventsRun(): void
    {
        $timer = $this->service();
        $timer->tick('t', 1.0, static function (): void {
            throw new \LogicException('should not run');
        });

        self::assertTrue($timer->cancel('t'));
        self::assertFalse($timer->cancel('t'));
        $this->now += 2.0;
        self::assertSame(0, $timer->runDue());
    }

    public function testExceptionIsIsolatedToItsOwnTask(): void
    {
        $timer = $this->service();
        $healthy = 0;

        $timer->tick('boom', 1.0, static function (): void {
            throw new \RuntimeException('expected failure');
        });
        $timer->tick('healthy', 1.0, static function () use (&$healthy): void {
            $healthy++;
        });

        $this->now += 1.0;
        self::assertSame(2, $timer->runDue());
        self::assertSame(1, $healthy);
        self::assertSame(1, $this->errorCount);
        self::assertSame('boom', $this->failed[0][0]);

        // 抛异常的任务下一周期照常触发，不被摘除
        $this->now += 1.0;
        self::assertSame(2, $timer->runDue());
        self::assertSame(2, $healthy);
        self::assertSame(2, $this->errorCount);
    }

    public function testSlowTickDoesNotCatchUpBacklog(): void
    {
        $timer = $this->service();
        $runs = 0;
        $timer->tick('t', 1.0, static function () use (&$runs): void {
            $runs++;
        });

        // 卡了 10 个周期：只补触发一次，之后从未来重新计时
        $this->now += 10.0;
        self::assertSame(1, $timer->runDue());
        self::assertSame(0, $timer->runDue());
        $this->now += 1.0;
        self::assertSame(1, $timer->runDue());
        self::assertSame(2, $runs);
    }

    public function testStatsAndNames(): void
    {
        $timer = $this->service();
        $timer->tick('a', 1.0, static function (): void {
        });
        $timer->after('b', 2.0, static function (): void {
        });

        self::assertSame(['a', 'b'], $timer->names());
        $this->now += 1.0;
        $timer->runDue();

        $stats = $timer->stats();
        self::assertSame(2, $stats['tasks']);
        self::assertSame(1, $stats['runs']);
        self::assertSame(0, $stats['errors']);
        self::assertFalse($stats['running']);
        self::assertSame($this->now, $stats['last_run_at']);
    }

    public function testSameNameOverwritesPreviousTask(): void
    {
        $timer = $this->service();
        $first = 0;
        $second = 0;
        $timer->tick('same', 1.0, static function () use (&$first): void {
            $first++;
        });
        $timer->tick('same', 1.0, static function () use (&$second): void {
            $second++;
        });

        $this->now += 1.0;
        $timer->runDue();

        self::assertSame(1, $timer->count());
        self::assertSame(0, $first);
        self::assertSame(1, $second);
    }

    public function testInvalidRegistrationRejected(): void
    {
        $timer = $this->service();

        $this->expectException(\InvalidArgumentException::class);
        $timer->tick('', 1.0, static function (): void {
        });
    }

    public function testNonPositiveIntervalRejected(): void
    {
        $timer = $this->service();

        $this->expectException(\InvalidArgumentException::class);
        $timer->tick('bad', 0.0, static function (): void {
        });
    }
}
