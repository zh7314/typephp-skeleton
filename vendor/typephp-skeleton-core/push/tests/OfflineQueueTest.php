<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Push\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Push\OfflineQueue;

final class OfflineQueueTest extends TestCase
{
    public function testDisabledQueueDropsAndReturnsEmpty(): void
    {
        $queue = new OfflineQueue(0, 0);

        self::assertFalse($queue->push('u1', ['cmd' => 'msg.new']));
        self::assertSame([], $queue->pop('u1', 10));
        self::assertSame(0, $queue->count('u1'));
    }
}
