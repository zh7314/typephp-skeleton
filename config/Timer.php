<?php

declare(strict_types=1);

namespace Config;

/**
 * 进程内定时任务（D4）。
 */
final class Timer
{
    /**
     * 业务任务开关：关闭后不注册 `App\Timer\DemoTimers`。
     *
     * ⚠️ 调度协程本身仍然会起：连接池空闲收缩（`pool.sweep`）挂在同一个 TimerService 上，
     * 那属于框架的内存卫生，不是业务任务。停掉它的方法是停整个服务，不是这个开关。
     */
    public const ENABLED = true;

    /**
     * 调度轮询间隔（秒）。精度即这个值：0.05 = 50ms。
     * 别调到 0.001——轮询本身会吃 CPU，精确定时不属于它的职责。
     */
    public const SWEEP_SECONDS = 0.05;
}
