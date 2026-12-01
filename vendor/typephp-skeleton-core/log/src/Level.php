<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/**
 * 日志级别（PSR-3 八级）。数值越大越严重，阈值比较用它。
 */
final class Level
{
    public const DEBUG = 100;
    public const INFO = 200;
    public const NOTICE = 250;
    public const WARNING = 300;
    public const ERROR = 400;
    public const CRITICAL = 500;
    public const ALERT = 550;
    public const EMERGENCY = 600;

    /** @var array<string, int> */
    private const MAP = [
        'debug' => self::DEBUG,
        'info' => self::INFO,
        'notice' => self::NOTICE,
        'warning' => self::WARNING,
        'error' => self::ERROR,
        'critical' => self::CRITICAL,
        'alert' => self::ALERT,
        'emergency' => self::EMERGENCY,
    ];

    public static function severity(string $level): int
    {
        $key = strtolower($level);
        return self::MAP[$key] ?? self::INFO;
    }

    public static function isValid(string $level): bool
    {
        return isset(self::MAP[strtolower($level)]);
    }

    /** @return array<int, string> */
    public static function names(): array
    {
        return ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
    }
}
