<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 事件监听器契约：事件对象强类型进入，监听器自己决定是否消费。
 */
interface EventListenerInterface
{
    public function handle(object $event): void;
}
