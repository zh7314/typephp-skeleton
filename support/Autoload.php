<?php

declare(strict_types=1);

/**
 * 极简 PSR-4 风格自动加载器（零 Composer 依赖）。
 *
 * 设计动机：TypePHP bin 模式会把 sources 里的类直接静态编译链接，
 * 运行时不需要 autoload；本加载器只为开发期普通 PHP CLI 服务。
 * 静态方法 + 无全局副作用，符合 TypePHP 兼容性边界。
 */

namespace Support;

final class Autoload
{
    /** 命名空间前缀 => 目录（相对项目根） */
    private const PREFIXES = [
        'App\\' => 'app/',
        'Support\\' => 'support/',
        'Config\\' => 'config/',
        'TypePhpSkeleton\\Kernel\\' => 'vendor/typephp-skeleton-core/kernel/src/',
        'TypePhpSkeleton\\Server\\' => 'vendor/typephp-skeleton-core/server/src/',
        'TypePhpSkeleton\\Route\\' => 'vendor/typephp-skeleton-core/route/src/',
        'TypePhpSkeleton\\Database\\' => 'vendor/typephp-skeleton-core/database/src/',
        'TypePhpSkeleton\\Schema\\' => 'vendor/typephp-skeleton-core/schema/src/',
        'TypePhpSkeleton\\Contracts\\' => 'vendor/typephp-skeleton-core/contracts/src/',
        'TypePhpSkeleton\\Log\\' => 'vendor/typephp-skeleton-core/log/src/',
        'TypePhpSkeleton\\Config\\' => 'vendor/typephp-skeleton-core/config/src/',
        'TypePhpSkeleton\\Cors\\' => 'vendor/typephp-skeleton-core/cors/src/',
        'TypePhpSkeleton\\Orm\\' => 'vendor/typephp-skeleton-core/orm/src/',
        'TypePhpSkeleton\\Redis\\' => 'vendor/typephp-skeleton-core/redis/src/',
        'TypePhpSkeleton\\Cache\\' => 'vendor/typephp-skeleton-core/cache/src/',
        'TypePhpSkeleton\\Session\\' => 'vendor/typephp-skeleton-core/session/src/',
        'TypePhpSkeleton\\Validation\\' => 'vendor/typephp-skeleton-core/validation/src/',
        'TypePhpSkeleton\\Event\\' => 'vendor/typephp-skeleton-core/event/src/',
        'TypePhpSkeleton\\RateLimiter\\' => 'vendor/typephp-skeleton-core/rate-limiter/src/',
        'TypePhpSkeleton\\Captcha\\' => 'vendor/typephp-skeleton-core/captcha/src/',
        'TypePhpSkeleton\\Jwt\\' => 'vendor/typephp-skeleton-core/jwt/src/',
        'TypePhpSkeleton\\Socket\\' => 'vendor/typephp-skeleton-core/socket/src/',
        'TypePhpSkeleton\\InternalApi\\' => 'vendor/typephp-skeleton-core/internal-api/src/',
        'TypePhpSkeleton\\Gateway\\' => 'vendor/typephp-skeleton-core/gateway/src/',
        'TypePhpSkeleton\\Push\\' => 'vendor/typephp-skeleton-core/push/src/',
        'TypePhpSkeleton\\Snowflake\\' => 'vendor/typephp-skeleton-core/snowflake/src/',
        'TypePhpSkeleton\\Sensitive\\' => 'vendor/typephp-skeleton-core/sensitive/src/',
    ];

    public static function boot(): void
    {
        spl_autoload_register(static function (string $class): void {
            foreach (self::PREFIXES as $prefix => $dir) {
                if (str_starts_with($class, $prefix)) {
                    $path = dirname(__DIR__) . '/' . $dir
                        . str_replace('\\', '/', substr($class, strlen($prefix)))
                        . '.php';
                    if (is_file($path)) {
                        // 必须 require_once：本加载器与 Composer 的 autoloader 可能同时注册
                        // （PHPUnit 里两者都在），同一个类文件被两边各 require 一次就会
                        // 「Cannot redeclare class」。
                        require_once $path;
                    }
                    return;
                }
            }
        });
    }
}
