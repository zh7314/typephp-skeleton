<?php

declare(strict_types=1);

namespace App\Timer;

use App\Service\Cms\LogPruner;
use TypePhpSkeleton\Server\Timer\TimerService;

/**
 * 维护类定时任务（不参与演示，`/api/test/timer` 也读不到它）。
 *
 * 目前只有一条：日志表水位清理。它原本是「写日志时 1/200 概率顺手删 500 行」，
 * 1/200 的触发率正好压在 P99 上，且删 500 行要 5–20ms；挪到调度协程后
 * 这段成本从「1% 的请求」变成「每分钟一次后台协程」，与用户请求彻底解耦。
 *
 * 注意：4 个副本都会注册这个任务，也就是每分钟最多 4 次并发清理。
 * `prune()` 带 `ORDER BY id ASC LIMIT 500`，重复执行只是把同一批删两次（第二次是空操作），
 * 比「加分布式锁」简单得多，也不需要 Redis。
 */
final class MaintenanceTimers
{
    public static function boot(TimerService $timers): void
    {
        // 先置位：此后请求路径上的 maybePrune() 直接返回，不再抢着删
        LogPruner::markScheduled();

        $timers->tick('maintenance.log-prune', 60.0, static function (): void {
            LogPruner::sweep();
        });
    }
}
