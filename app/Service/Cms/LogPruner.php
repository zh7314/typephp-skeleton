<?php

declare(strict_types=1);

namespace App\Service\Cms;

use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 日志表的水位清理（Z9.2）。
 *
 * `admin_log` 与 `request_log` 只会增：每个后台请求写一条、每个前台请求写两条。
 * 原版没有清理，跑上几个月就是百万行 —— 日志页翻页变慢，备份体积也被它们撑大。
 *
 * 为什么不用定时器：这个项目里 `Swoole\Timer::tick` 在 AOT 下不可用（早先的结论），
 * 而当时也还没有自己的调度器，所以做成「写日志时按概率顺手看一眼」。
 * **现在已经有 `Server\Timer\TimerService`**（50ms 轮询的调度协程，见 Kernel::serve），
 * 常驻服务里改由 `App\Timer\MaintenanceTimers` 每分钟无条件跑一轮 `sweep()`：
 * 1/200 的触发率正好落在 P99 边界上，那 20ms 的毛刺不该由用户请求承担。
 * `maybePrune()` 保留为「timer.enabled=false / 单测 / CLI」时的兜底。
 *
 * 保留 90 天：后台操作日志的用途是「最近谁动了什么」，超过一个季度基本不会再看。
 * 想改就改 `RETAIN_DAYS`，不要加配置键——配置键要进门禁的注册表，为这点事不值。
 *
 * 清理失败的唯一后果是日志继续涨，所以只 `error_log`，绝不把异常抛给业务请求。
 */
final class LogPruner
{
    /** 保留天数 */
    public const RETAIN_DAYS = 90;

    /** 超过这个行数才值得清（低于它就算全是老数据也不动，避免把演示数据清空） */
    public const MAX_ROWS = 20000;

    /** 写日志时触发清理的概率：1/200 */
    private const ONE_IN = 200;

    /** 单次最多删多少行，避免长事务 */
    public const PRUNE_LIMIT = 500;

    /** 参与清理的表 */
    public const TABLES = ['typephp_cms.admin_log', 'typephp_cms.request_log'];

    /** 定时器是否已接管；接管后请求路径上的概率触发直接跳过（避免两条路径同时删） */
    private static bool $scheduled = false;

    /** 由 `App\Timer\MaintenanceTimers` 注册周期任务时调用 */
    public static function markScheduled(): void
    {
        self::$scheduled = true;
    }

    /**
     * 概率触发：绝大多数调用在这里只花一次 `random_int`。
     *
     * 常驻服务里 `MaintenanceTimers` 已经按分钟调用 `sweep()`，这条路径立刻返回；
     * 只有 `timer.enabled = false`（或单测 / CLI）时才保留 1/200 的兜底。
     */
    public static function maybePrune(): void
    {
        if (self::$scheduled) {
            return;
        }
        if (random_int(1, self::ONE_IN) !== 1) {
            return;
        }

        self::sweep();
    }

    /** 无条件清理一轮（定时任务入口；失败只记日志，不影响任何请求） */
    public static function sweep(): void
    {
        try {
            $cutoff = self::cutoff(self::RETAIN_DAYS);
            foreach (self::TABLES as $table) {
                $count = (new Builder())->table($table)->count();
                if ($count <= self::MAX_ROWS) {
                    continue;
                }
                self::prune($table, $cutoff, self::PRUNE_LIMIT);
            }
        } catch (\Throwable $e) {
            error_log('[log-prune] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * 删 `create_at < cutoff` 的最老 N 行；返回删除条数。
     *
     * 按 id 升序 + limit：保证每次删的是最老的，且单次工作量有上限。
     * 参数显式传入（而不是内部算日期）是为了可测：测试用一个很老的 cutoff，
     * 就只会命中它自己造的行，不会把种子数据一起清掉。
     */
    public static function prune(string $table, string $cutoff, int $limit = self::PRUNE_LIMIT): int
    {
        if (!in_array($table, self::TABLES, true)) {
            return 0;
        }

        return (new Builder())
            ->table($table)
            ->where('create_at', '<', $cutoff)
            ->orderBy('id', 'asc')
            ->limit($limit)
            ->delete();
    }

    /** 保留 N 天的时间下界（`Y-m-d H:i:s`，与两张表的 datetime 列同为服务器本地时间） */
    public static function cutoff(int $days): string
    {
        return date('Y-m-d H:i:s', time() - max(1, $days) * 86400);
    }
}
