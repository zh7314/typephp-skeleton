<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Event;

/**
 * 事件基类（C5）：只管「是否停止传播」，业务字段由子类声明成 readonly 属性。
 *
 * 为什么不用「事件名 + 数组载荷」：数组载荷在 AOT 下没有类型信息，
 * 监听器只能靠字符串键猜；类型化事件让 `handle()` 里 `instanceof` 一次就拿到强类型字段。
 */
abstract class Event
{
    private bool $propagationStopped = false;

    /** 停止后续监听器（当前监听器仍会执行完） */
    final public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }

    final public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }
}
