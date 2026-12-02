<?php

declare(strict_types=1);

namespace Config;

/**
 * 进程内定时任务（D4）。
 */
final class Timer
{
    /** 总开关；关闭后服务端不启动调度协程（demo 任务也不注册） */
    public const ENABLED = true;

    /**
     * 调度轮询间隔（秒）。精度即这个值：0.05 = 50ms。
     * 别调到 0.001——轮询本身会吃 CPU，精确定时不属于它的职责。
     */
    public const SWEEP_SECONDS = 0.05;
}
