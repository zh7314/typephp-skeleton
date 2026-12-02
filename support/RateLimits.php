<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\RateLimiter\InProcessStore;
use TypePhpSkeleton\RateLimiter\RateLimiter;
use TypePhpSkeleton\RateLimiter\RateLimitResult;
use TypePhpSkeleton\RateLimiter\RedisStore;

/**
 * 限流门面（C6）：按配置装配驱动，进程内单例。
 *
 * 默认 inprocess（本地无需 Redis）；容器 / 多实例把 `TYPEPHP_SKELETON_RATE_LIMITER_DRIVER=redis` 打开。
 */
final class RateLimits
{
    private static ?RateLimiter $limiter = null;

    public static function limiter(): RateLimiter
    {
        if (self::$limiter === null) {
            $driver = (string) Repository::get('rate_limiter.driver', 'inprocess');
            $prefix = (string) Repository::get('rate_limiter.prefix', 'rate:');
            $store = $driver === 'redis' ? new RedisStore($prefix) : new InProcessStore();
            self::$limiter = new RateLimiter(
                $store,
                (int) Repository::get('rate_limiter.limit', 3),
                (int) Repository::get('rate_limiter.window', 10),
                $prefix,
            );
        }

        return self::$limiter;
    }

    public static function attempt(string $key): RateLimitResult
    {
        return self::limiter()->attempt($key);
    }

    public static function reset(): void
    {
        self::$limiter = null;
    }
}
