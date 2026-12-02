<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Connection\RegistryHolder;
use TypePhpSkeleton\Server\Connection\SseConnection;
use TypePhpSkeleton\Server\Listener\SseListener;

/**
 * D5：SSE 路径分流、队列语义、注册表引用。
 */
final class SseTest extends TestCase
{
    protected function tearDown(): void
    {
        RegistryHolder::reset();
    }

    public function testPathMatching(): void
    {
        $listener = new SseListener('/events', new ConnectionRegistry());

        self::assertTrue($listener->matchesPath('/events', 'GET'));
        self::assertTrue($listener->matchesPath('/events?channel=room', 'get'));
        self::assertFalse($listener->matchesPath('/events', 'POST'));
        self::assertFalse($listener->matchesPath('/ws', 'GET'));
        self::assertFalse($listener->matchesPath('/events/extra', 'GET'));
    }

    public function testGroupNameUsesPrefix(): void
    {
        $listener = new SseListener('/events', new ConnectionRegistry(), 'sse:');

        self::assertSame('sse:room', $listener->group('room'));
    }

    public function testConnectionQueuesMessagesAndCloseSentinel(): void
    {
        \Swoole\Coroutine\run(static function (): void {
            $connection = new SseConnection('c1', 4);
            self::assertTrue($connection->send('hello'));
            self::assertSame('hello', $connection->next(0.1));

            // 超时返回空串（该发心跳），不是 false
            self::assertSame('', $connection->next(0.01));

            $connection->close();
            self::assertTrue($connection->isClosed());
            self::assertNull($connection->next(0.1));
            self::assertFalse($connection->send('after close'));
        });
    }

    public function testRegistryHolderSharesRegistry(): void
    {
        self::assertNull(RegistryHolder::get());

        $registry = new ConnectionRegistry();
        RegistryHolder::set($registry);
        self::assertSame($registry, RegistryHolder::get());

        RegistryHolder::reset();
        self::assertNull(RegistryHolder::get());
    }
}
