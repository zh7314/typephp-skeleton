<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\ConnectionInterface;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Relay\RelayTarget;
use TypePhpSkeleton\Server\Relay\WsRelay;

/**
 * E 剩余项：WS 跨副本中继的消息格式、origin 去重、三种目标（uid/group/all）分发。
 */
final class WsRelayTest extends TestCase
{
    public function testFormatAndParseRoundTrip(): void
    {
        $payload = WsRelay::format(RelayTarget::UID, 'u1', "多行\n消息", 'host:1');
        $event = WsRelay::parse($payload);

        self::assertNotNull($event);
        self::assertSame(RelayTarget::UID, $event['type']);
        self::assertSame('u1', $event['value']);
        self::assertSame("多行\n消息", $event['message']);
        self::assertSame('host:1', $event['origin']);
        // 中文不转义，方便抓包和日志排查
        self::assertStringContainsString('多行', $payload);
    }

    public function testParseRejectsMalformedPayload(): void
    {
        self::assertNull(WsRelay::parse('not-json'));
        self::assertNull(WsRelay::parse('[]'));
        self::assertNull(WsRelay::parse('{"type":"uid","value":"u1","message":"m"}'));
        self::assertNull(WsRelay::parse('{"type":"nope","value":"v","message":"m","origin":"o"}'));
        self::assertNull(WsRelay::parse('{"type":"uid","value":"","message":"m","origin":"o"}'));
        self::assertNull(WsRelay::parse('{"type":"group","value":"g1","origin":"o"}'));
        self::assertNull(WsRelay::parse('{"type":"all","value":"","message":"m","origin":1}'));
    }

    public function testParseAllowsEmptyValueForBroadcast(): void
    {
        $event = WsRelay::parse(WsRelay::format(RelayTarget::ALL, '', 'hello', 'host:2'));

        self::assertNotNull($event);
        self::assertSame(RelayTarget::ALL, $event['type']);
        self::assertSame('', $event['value']);
    }

    public function testAcceptSkipsOwnOrigin(): void
    {
        $registry = new ConnectionRegistry();
        $connection = new WsRelayFakeConnection('c1');
        $registry->add($connection, 'u1');

        $relay = new WsRelay('ws:relay', 'host:1');

        self::assertSame(0, $relay->accept(WsRelay::format(RelayTarget::UID, 'u1', 'mine', 'host:1'), $registry));
        self::assertSame([], $connection->sent);
    }

    public function testAcceptRoutesUidGroupAndAll(): void
    {
        $registry = new ConnectionRegistry();
        $byUid = new WsRelayFakeConnection('c1');
        $byGroup = new WsRelayFakeConnection('c2');
        $loose = new WsRelayFakeConnection('c3');
        $registry->add($byUid, 'u1');
        $registry->add($byGroup);
        $registry->bindGroup('room:1', 'c2');
        $registry->add($loose);

        $relay = new WsRelay('ws:relay', 'host:1');

        self::assertSame(1, $relay->accept(WsRelay::format(RelayTarget::UID, 'u1', 'to-uid', 'host:2'), $registry));
        self::assertSame(['to-uid'], $byUid->sent);
        self::assertSame([], $byGroup->sent);

        self::assertSame(1, $relay->accept(WsRelay::format(RelayTarget::GROUP, 'room:1', 'to-room', 'host:2'), $registry));
        self::assertSame(['to-room'], $byGroup->sent);

        // 广播：三条连接全部命中（含已绑 uid / group 的）
        self::assertSame(3, $relay->accept(WsRelay::format(RelayTarget::ALL, '', 'to-all', 'host:2'), $registry));
        self::assertSame(['to-uid', 'to-all'], $byUid->sent);
        self::assertSame(['to-room', 'to-all'], $byGroup->sent);
        self::assertSame(['to-all'], $loose->sent);
    }

    public function testAcceptWithoutTargetReturnsZero(): void
    {
        $registry = new ConnectionRegistry();
        $relay = new WsRelay('ws:relay', 'host:1');

        self::assertSame(0, $relay->accept(WsRelay::format(RelayTarget::UID, 'nobody', 'x', 'host:2'), $registry));
        self::assertSame(0, $relay->accept(WsRelay::format(RelayTarget::GROUP, 'no-room', 'x', 'host:2'), $registry));
        self::assertSame(0, $relay->accept(WsRelay::format(RelayTarget::ALL, '', 'x', 'host:2'), $registry));
        self::assertSame(0, $relay->accept('not-json', $registry));
    }
}

final class WsRelayFakeConnection implements ConnectionInterface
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
