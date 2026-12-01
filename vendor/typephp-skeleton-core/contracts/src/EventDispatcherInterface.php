<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 事件分发契约：dispatch 签名对齐 PSR-14（接收事件对象，返回同一事件对象）。
 *
 * 监听器是类型化类对象（实现 EventListenerInterface），不做闭包监听，
 * 以便 AOT 编译期确定调用目标。
 */
interface EventDispatcherInterface
{
    public function dispatch(object $event): object;

    /** @param class-string $eventClass @param class-string $listenerClass */
    public function listen(string $eventClass, string $listenerClass): void;

    /** @param class-string $eventClass @param class-string $listenerClass */
    public function stopListen(string $eventClass, string $listenerClass): void;
}
