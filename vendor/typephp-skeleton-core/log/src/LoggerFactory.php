<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

use TypePhpSkeleton\Config\Repository;

/**
 * 按 `log.*` 配置组装 logger，并按 channel 缓存（常驻进程下只建一次句柄）。
 *
 * 用法：`LoggerFactory::make()->info('...')`；不同用途用 `LoggerFactory::make('sql')` 分文件。
 */
final class LoggerFactory
{
    /** @var array<string, Logger> */
    private static array $instances = [];

    public static function make(string $channel = 'app'): Logger
    {
        if (isset(self::$instances[$channel])) {
            return self::$instances[$channel];
        }
        $level = Level::severity((string) Repository::get('log.level', 'info'));
        $handler = new FileHandler(
            (string) Repository::get('log.path', 'runtime/logs'),
            $channel,
            '.log',
            $level,
            self::formatter(),
            (int) Repository::get('log.flush_bytes', 8192),
        );
        $handlers = [$handler];
        if ((bool) Repository::get('log.stdout', false)) {
            $handlers[] = new StreamHandler(
                'stdout',
                $level,
                self::formatter(),
            );
        }
        $logger = new Logger($channel, $handlers);
        self::$instances[$channel] = $logger;
        return $logger;
    }

    private static function formatter(): FormatterInterface
    {
        if ((string) Repository::get('log.format', 'line') === 'json') {
            return new JsonFormatter();
        }
        return new LineFormatter();
    }

    /** 优雅停机/测试清理：刷缓冲并丢弃缓存实例 */
    public static function flushAll(): void
    {
        foreach (self::$instances as $logger) {
            $logger->flush();
        }
    }

    public static function closeAll(): void
    {
        foreach (self::$instances as $logger) {
            $logger->close();
        }
        self::$instances = [];
    }
}
