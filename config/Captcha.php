<?php

declare(strict_types=1);

namespace Config;

/**
 * 验证码配置（C7）。
 *
 * 状态存在 cache 包当前默认存储里（`config/Cache.php` 的 STORE）：
 * 单机开发用 file，多实例部署把 `TYPEPHP_SKELETON_CACHE_STORE=redis` 打开，
 * 验证码跟着 cache 一起共享，不需要单独配驱动。
 *
 * 为什么字符集默认剔除 0/O、1/I、5/S、2/Z：位图字形再清晰，用户也会认错；
 * 验证码的价值在「拦脚本」，不在「为难人」。
 */
final class Captcha
{
    /** 字符个数（SVG 类型） */
    public const LENGTH = 4;

    /** 有效期（秒） */
    public const TTL = 120;

    /** 允许答错次数，用完即作废 */
    public const MAX_ATTEMPTS = 3;

    /** 缓存键前缀 */
    public const PREFIX = 'captcha:';

    /** 字符集（必须是 Glyphs 表里有的字符） */
    public const CHARSET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** SVG 画布宽（px） */
    public const WIDTH = 120;

    /** SVG 画布高（px） */
    public const HEIGHT = 40;
}
