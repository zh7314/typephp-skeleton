<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\ConnectionInterface;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Relay\SseRelay;

/**
 * D5.1：中继消息格式、origin 去重、坏包丢弃。
 */
final class RelayTest extends TestCase
{
    public function testFormatAndParseRoundTrip(): void
    {
        $payload = SseRelay::format('sse:room', "多行\n消息", 'host:1');
        $event = SseRelay::parse($payload);

        self::assertNotNull($event);
        self::assertSame('sse:room', $event['group']);
        self::assertSame("多行\n消息", $event['message']);
        self::assertSame('host:1', $event['origin']);
    }

    public function testParseRejectsMalformedPayload(): void
    {
        self::assertNull(SseRelay::parse('not-json'));
        self::assertNull(SseRelay::parse('{"group":"","message":"x"}'));
        self::assertNull(SseRelay::parse('{"group":"g"}'));
        self::assertNull(SseRelay::parse('[]'));
    }

    public function testAcceptSkipsOwnOrigin(): void
    {
        $registry = new ConnectionRegistry();
        $connection = new RelayFakeConnection('c1');
        $registry->add($connection);
        $registry->bindGroup('sse:room', 'c1');

        $relay = new SseRelay('sse:relay', 'host:1');
        self::assertSame(0, $relay->accept(SseRelay::format('sse:room', 'mine', 'host:1'), $registry));
        self::assertSame([], $connection->sent);
    }

    public function testAcceptDeliversForeignMessage(): void
    {
        $registry = new ConnectionRegistry();
        $connection = new RelayFakeConnection('c1');
        $registry->add($connection);
        $registry->bindGroup('sse:room', 'c1');

        $relay = new SseRelay('sse:relay', 'host:1');
        self::assertSame(1, $relay->accept(SseRelay::format('sse:room', 'from-b', 'host:2'), $registry));
        self::assertSame(['from-b'], $connection->sent);

        // 没人订阅的组：投递 0，不抛
        self::assertSame(0, $relay->accept(SseRelay::format('sse:other', 'x', 'host:2'), $registry));
    }
}

final class RelayFakeConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $sent = [];

    public function __construct(private readonly string $connectionId)
    {
    }

    public function id(): string
    {
        return $this->connectionId;
    }

    public function send(string $data): bool
    {
        $this->sent[] = $data;

        return true;
    }

    public function close(): void
    {
    }

    public function isClosed(): bool
    {
        return false;
    }
}
