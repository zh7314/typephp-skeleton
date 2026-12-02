<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Cache\Cache;
use TypePhpSkeleton\Captcha\Captcha;
use TypePhpSkeleton\Captcha\SvgRenderer;
use TypePhpSkeleton\Config\Repository;

/**
 * 验证码门面（C7）：按配置装配，进程内单例。
 *
 * 存储走 cache 包当前默认存储（file / redis），captcha 包本身只认 `Contracts\CacheInterface`，
 * 所以这里换 `TYPEPHP_SKELETON_CACHE_STORE` 就能让验证码跟着缓存一起共享。
 */
final class Captchas
{
    private static ?Captcha $captcha = null;

    public static function make(): Captcha
    {
        if (self::$captcha === null) {
            self::$captcha = new Captcha(
                Cache::store(),
                (int) Repository::get('captcha.length', 4),
                (int) Repository::get('captcha.ttl', 120),
                (int) Repository::get('captcha.max_attempts', 3),
                (string) Repository::get('captcha.prefix', 'captcha:'),
                (string) Repository::get('captcha.charset', '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'),
                new SvgRenderer(
                    (int) Repository::get('captcha.width', 120),
                    (int) Repository::get('captcha.height', 40),
                ),
            );
        }

        return self::$captcha;
    }

    public static function reset(): void
    {
        self::$captcha = null;
    }
}
