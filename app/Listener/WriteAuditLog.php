<?php

declare(strict_types=1);

namespace App\Listener;

use App\Event\UserRegistered;
use TypePhpSkeleton\Contracts\EventListenerInterface;

/**
 * 写审计日志（C5 示例监听器）。
 */
final class WriteAuditLog implements EventListenerInterface
{
    public function handle(object $event): void
    {
        if ($event instanceof UserRegistered) {
            $event->handledBy[] = 'WriteAuditLog';
        }
    }
}
