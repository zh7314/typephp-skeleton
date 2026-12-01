<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Config;

/**
 * 环境变量覆盖：`TYPEPHP_SKELETON_<KEY>` → 配置值。
 *
 * 约定：环境变量一律当字符串读入，再按**原值的类型**转换：
 * - bool 值认 `1/true/on/yes/y` 与 `0/false/off/no/n`，其他写法视为无效、保留原值（不猜）
 * - 数字值非数字时保留原值
 * - 数组值按 JSON 解析，解析失败保留原值
 *
 * 这样容器里 `TYPEPHP_SKELETON_SERVER_WORKER_COUNT=8` 就够用，不需要额外的类型标注。
 */
final class EnvOverride
{
    public static function apply(string $key, mixed $value): mixed
    {
        $env = getenv(Repository::envName($key));
        if ($env === false) {
            return $value;
        }

        return self::cast((string) $env, $value);
    }

    /**
     * 按 `$current` 的类型把环境变量字符串转成目标值；无法转换时返回 `$current`。
     */
    public static function cast(string $env, mixed $current): mixed
    {
        $raw = trim($env);

        if (is_bool($current)) {
            $bool = self::parseBool($raw);
            return $bool ?? $current;
        }
        if (is_int($current)) {
            return is_numeric($raw) ? (int) $raw : $current;
        }
        if (is_float($current)) {
            return is_numeric($raw) ? (float) $raw : $current;
        }
        if (is_array($current)) {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : $current;
        }

        return $env;
    }

    /**
     * 不叫 `toBool()`：`toBool` 是 TypePHP 的保留关键词方法，普通类只允许声明
     * 「public、非 static、无参、返回 bool」的同名方法，其余签名一律编译报错。
     */
    private static function parseBool(string $value): ?bool
    {
        $normalized = strtolower($value);
        if (in_array($normalized, ['1', 'true', 'on', 'yes', 'y'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'off', 'no', 'n'], true)) {
            return false;
        }

        return null;
    }
}
