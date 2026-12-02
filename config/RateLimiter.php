<?php

declare(strict_types=1);

namespace Config;

/**
 * 限流配置（C6）。
 *
 * DRIVER=inprocess：每个 worker 各算各的，单机兜底；
 * DRIVER=redis：多实例共享计数（登录、发信、验证码必须用这个）。
 */
final class RateLimiter
{
    /** inprocess / redis */
    public const DRIVER = 'inprocess';

    /** 默认窗口内允许次数 */
    public const LIMIT = 3;

    /** 窗口长度（秒） */
    public const WINDOW = 10;

    /** 键前缀：同一存储多业务共用时隔离 */
    public const PREFIX = 'rate:';
}
