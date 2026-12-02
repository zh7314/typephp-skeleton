<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Event;

use TypePhpSkeleton\Contracts\EventDispatcherInterface;
use TypePhpSkeleton\Contracts\EventListenerInterface;
use TypePhpSkeleton\Event\Exception\InvalidListener;

/**
 * 事件分发器（C5）：按**事件类名**找监听器，按注册顺序执行，支持停止传播。
 *
 * 设计取舍：
 * - 键是 `class-string` 而不是事件名字符串——类型化事件 + 类名索引，编译期就能看出谁监听谁；
 * - `listen()` 接受类名并自行实例化（契约如此），监听器必须无构造参数、无状态；
 *   有状态需求自己在监听器里注入（后续上容器时再改）；
 * - 监听器实例**按类缓存**，同一事件多次 dispatch 不会反复 new；
 * - 不做通配符、不做优先级：顺序 = 注册顺序，简单可预测，配置表里能一眼看出链路。
 */
final class Dispatcher implements EventDispatcherInterface
{
    /** @var array<string, array<int, class-string>> 事件类 => 监听器类（注册顺序） */
    private array $listeners = [];

    /** @var array<string, EventListenerInterface> 监听器类 => 实例 */
    private array $instances = [];

    /**
     * @param array<class-string, array<int, class-string>> $map 事件类 => 监听器类列表
     */
    public function __construct(array $map = [])
    {
        foreach ($map as $eventClass => $listenerClasses) {
            foreach ($listenerClasses as $listenerClass) {
                $this->listen($eventClass, $listenerClass);
            }
        }
    }

    /** @param class-string $listenerClass */
    public function listen(string $eventClass, string $listenerClass): void
    {
        $this->assertListener($listenerClass);

        $current = $this->listeners[$eventClass] ?? [];
        if (in_array($listenerClass, $current, true)) {
            return; // 重复注册幂等，避免同一监听器跑两遍
        }
        $current[] = $listenerClass;
        $this->listeners[$eventClass] = $current;
    }

    /** @param class-string $listenerClass */
    public function stopListen(string $eventClass, string $listenerClass): void
    {
        $current = $this->listeners[$eventClass] ?? [];
        $kept = [];
        foreach ($current as $item) {
            if ($item !== $listenerClass) {
                $kept[] = $item;
            }
        }
        if ($kept === []) {
            unset($this->listeners[$eventClass]);

            return;
        }
        $this->listeners[$eventClass] = $kept;
    }

    /**
     * 分发：监听器按注册顺序执行；事件调用 `stopPropagation()` 后不再往后传。
     */
    public function dispatch(object $event): object
    {
        $eventClass = get_class($event);
        $listenerClasses = $this->listeners[$eventClass] ?? [];

        foreach ($listenerClasses as $listenerClass) {
            $listener = $this->instance($listenerClass);
            $listener->handle($event);

            if ($event instanceof Event && $event->isPropagationStopped()) {
                break;
            }
        }

        return $event;
    }

    public function hasListeners(string $eventClass): bool
    {
        return ($this->listeners[$eventClass] ?? []) !== [];
    }

    /** @return array<int, class-string> */
    public function listenersFor(string $eventClass): array
    {
        return $this->listeners[$eventClass] ?? [];
    }

    /** 清空所有注册与实例（测试与长驻进程重载配置用） */
    public function reset(): void
    {
        $this->listeners = [];
        $this->instances = [];
    }

    /** @param class-string $listenerClass */
    private function instance(string $listenerClass): EventListenerInterface
    {
        if (isset($this->instances[$listenerClass])) {
            return $this->instances[$listenerClass];
        }
        // 动态类名与 kernel 的 `new $class()` 同款：监听器类都在编译范围内，运行时按类名实例化
        $listener = new $listenerClass();
        if (!$listener instanceof EventListenerInterface) {
            throw new InvalidListener('监听器必须实现 EventListenerInterface：' . $listenerClass);
        }
        $this->instances[$listenerClass] = $listener;

        return $listener;
    }

    private function assertListener(string $listenerClass): void
    {
        if (!is_subclass_of($listenerClass, EventListenerInterface::class)) {
            throw new InvalidListener('监听器必须实现 EventListenerInterface：' . $listenerClass);
        }
    }
}
