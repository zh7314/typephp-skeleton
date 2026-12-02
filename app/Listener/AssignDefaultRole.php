<?php

declare(strict_types=1);

namespace App\Listener;

use App\Event\UserRegistered;
use TypePhpSkeleton\Contracts\EventListenerInterface;

/**
 * 注册后分配默认角色（C5 示例监听器）。
 */
final class AssignDefaultRole implements EventListenerInterface
{
    public function handle(object $event): void
    {
        if ($event instanceof UserRegistered) {
            $event->handledBy[] = 'AssignDefaultRole';
        }
    }
}
