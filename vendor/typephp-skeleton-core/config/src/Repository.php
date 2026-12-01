<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Config;

use TypePhpSkeleton\Contracts\LoggerInterface;

/**
 * 配置仓库：`Repository::get('app.debug')`。
 *
 * 实现取舍：
 * - 首次读取时把 `Registry` 全部取值 + 环境变量覆盖算一遍，结果缓存在静态数组里；
 *   之后每次 `get` 只是一次 `array_key_exists` + 下标取值（热路径上可忽略）。
 * - 未知键**不抛异常**：返回调用方给的默认值，并记一次 miss（`misses()` 可查，便于自检），
 *   同时只向注入的 logger 告警一次——配置错误不该让线上请求 500。
 * - 缓存是进程级的：协程/worker 间共享。要热更新只能重启（与 TypePHP AOT 的「编译期配置」一致）。
 */
final class Repository
{
    private const ENV_PREFIX = 'TYPEPHP_SKELETON_';

    /** @var array<string, mixed>|null */
    private static ?array $values = null;

    /** @var array<int, string> */
    private static array $misses = [];

    private static ?LoggerInterface $logger = null;

    private static bool $warned = false;

    /** 注入 logger 后，未知键告警才会真正落日志（不注入则只记 misses）。 */
    public static function setLogger(?LoggerInterface $logger): void
    {
        self::$logger = $logger;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $values = self::values();
        if (array_key_exists($key, $values)) {
            return $values[$key];
        }

        self::miss($key);

        return $default;
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, self::values());
    }

    /**
     * @return array<string, mixed> 全部已注册键的当前值
     */
    public static function all(): array
    {
        return self::values();
    }

    /**
     * @return array<int, string> 进程内存里查过的未知键（自检/排查用）
     */
    public static function misses(): array
    {
        return self::$misses;
    }

    /** `app.debug` → `TYPEPHP_SKELETON_APP_DEBUG` */
    public static function envName(string $key): string
    {
        return self::ENV_PREFIX . strtoupper(strtr($key, '.-', '__'));
    }

    /** 清缓存（测试与自检用；常驻进程里没有热重载需求） */
    public static function reset(): void
    {
        self::$values = null;
        self::$misses = [];
        self::$warned = false;
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(): array
    {
        $cached = self::$values;
        if ($cached !== null) {
            return $cached;
        }

        $values = [];
        foreach (Registry::providers() as $key => $provider) {
            $values[$key] = EnvOverride::apply($key, $provider());
        }
        self::$values = $values;

        return $values;
    }

    private static function miss(string $key): void
    {
        self::$misses[] = $key;

        if (self::$warned || self::$logger === null) {
            return;
        }
        self::$warned = true;
        self::$logger->warning('config key not registered: {key}', [
            'key' => $key,
            'known' => count(Registry::providers()),
        ]);
    }
}
