<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Event\Tests\Fixtures;

use TypePhpSkeleton\Contracts\EventListenerInterface;

/**
 * 用静态计数验证「监听器实例按类缓存」。
 */
final class CounterListener implements EventListenerInterface
{
    public static int $calls = 0;

    public int $constructed = 0;

    public function __construct()
    {
        $this->constructed = ++self::$calls;
    }

    public function handle(object $event): void
    {
        if ($event instanceof TestEvent) {
            $event->log[] = 'counter#' . $this->constructed;
        }
    }
}
