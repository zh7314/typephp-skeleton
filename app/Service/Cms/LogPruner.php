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
 * 而且引入常驻定时任务会多一份生命周期要管。改成「写日志时按概率顺手看一眼」：
 * 每 200 次写触发一次，先 `count`，超过水位才删，**代价摊平到 1/200，且不需要进程常驻**。
 * 1/200 这个数不是拍脑袋：日志本来就写得很频繁，200 次里清一次，单次最多删 500 行，
 * 大表也不会因为一次 DELETE 卡住请求。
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

    /**
     * 概率触发：绝大多数调用在这里只花一次 `random_int`。
     */
    public static function maybePrune(): void
    {
        if (random_int(1, self::ONE_IN) !== 1) {
            return;
        }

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
