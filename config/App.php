<?php

declare(strict_types=1);

namespace Config;

/**
 * 应用配置（webman config/app.php 的 TypePHP 对应物）。
 *
 * 为什么用类而不是 return 数组：TypePHP bin 模式全局作用域只允许声明，
 * config.php 顶层 `return [...]` 属可执行语句无法直接编译；类常量/静态方法可编译。
 */
final class App
{
    public const NAME = 'TypePhpSkeleton';
    public const VERSION = '0.1.0';
    public const DEBUG = false;
    public const TIMEZONE = 'Asia/Shanghai';
    public const ERROR_REPORTING = E_ALL;

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return [
            'name' => self::NAME,
            'version' => self::VERSION,
            'debug' => self::DEBUG,
            'default_timezone' => self::TIMEZONE,
            'error_reporting' => self::ERROR_REPORTING,
        ];
    }
}
