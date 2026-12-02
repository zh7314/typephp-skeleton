<?php

declare(strict_types=1);

namespace App\Timer;

use TypePhpSkeleton\Server\Timer\TimerService;

/**
 * D4 示例任务 + 观测计数器（`/api/test/timer` 读取）。
 *
 * 三个任务故意设计成能证明三件事：
 *   1. tick 在跑（ticks 递增）；
 *   2. 一次性任务只跑一次（once_ran 从 0 变 1 后不再变）；
 *   3. 一个任务抛异常不影响其它任务（boom 每 3s 抛一次，ticks 照常涨）。
 */
final class DemoTimers
{
    public static int $ticks = 0;

    public static int $onceRan = 0;

    public static int $boomRuns = 0;

    public static float $startedAt = 0.0;

    public static function boot(TimerService $timers): void
    {
        self::$startedAt = microtime(true);

        // 1s 周期：观测用
        $timers->tick('demo.tick', 1.0, static function (): void {
            self::$ticks++;
        });

        // 3s 后只跑一次
        $timers->after('demo.once', 3.0, static function (): void {
            self::$onceRan++;
        });

        // 每 5s 抛一次：验证异常隔离（错误计数由 TimerService 统计）
        $timers->tick('demo.boom', 5.0, static function (): void {
            self::$boomRuns++;
            throw new \RuntimeException('demo task failure (expected)');
        });
    }

    /** @return array{pid: int, ticks: int, once_ran: int, boom_runs: int, uptime: float} */
    public static function snapshot(): array
    {
        return [
            'pid' => getmypid(),
            'ticks' => self::$ticks,
            'once_ran' => self::$onceRan,
            'boom_runs' => self::$boomRuns,
            'uptime' => self::$startedAt > 0 ? round(microtime(true) - self::$startedAt, 2) : 0.0,
        ];
    }
}
