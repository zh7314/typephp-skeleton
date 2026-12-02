<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Event\Dispatcher;

/**
 * 事件门面（C5）：懒加载单例，配置来自 `Config\Event::LISTENERS`。
 *
 * 为什么单例：监听器按类缓存实例，每个请求都重建会丢掉「构造一次」的收益；
 * Swoole 常驻进程里配置不变，单例安全。测试用 `reset()` 清状态。
 */
final class Events
{
    private static ?Dispatcher $dispatcher = null;

    public static function dispatcher(): Dispatcher
    {
        if (self::$dispatcher === null) {
            /** @var array<class-string, array<int, class-string>> $map */
            $map = \Config\Event::LISTENERS;
            self::$dispatcher = new Dispatcher($map);
        }

        return self::$dispatcher;
    }

    public static function dispatch(object $event): object
    {
        return self::dispatcher()->dispatch($event);
    }

    public static function reset(): void
    {
        self::$dispatcher = null;
    }
}
