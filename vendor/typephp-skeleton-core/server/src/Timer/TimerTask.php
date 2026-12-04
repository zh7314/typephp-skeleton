<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Timer;

/**
 * 单个定时任务的内部状态（TimerService 专用）。
 *
 * 为什么要用对象而不是嵌套数组：AOT（tpc）对「数组里的数组做 `+=`」会算错，
 * 实测把 `next` 变成了 2 倍 epoch，之后所有 tick 永远不到期（master/worker 下
 * 表现为定时器跑两下就静默停掉）。改成类型化属性 + 显式 `$a = $a + $b` 后正常。
 *
 * 纯数据载体，不做校验；校验留在 TimerService::register()。
 */
final class TimerTask
{
    public function __construct(
        public float $interval,
        public float $next,
        public bool $repeat,
        public \Closure $callback,
    ) {
    }
}
