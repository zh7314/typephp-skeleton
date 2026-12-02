<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Event\Tests\Fixtures;

use TypePhpSkeleton\Contracts\EventListenerInterface;

final class StopListener implements EventListenerInterface
{
    public function handle(object $event): void
    {
        if ($event instanceof TestEvent) {
            $event->log[] = 'stop';
            $event->stopPropagation();
        }
    }
}
