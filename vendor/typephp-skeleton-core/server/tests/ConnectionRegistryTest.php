<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\ConnectionInterface;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Listener\WebSocketListener;

final class ConnectionRegistryTest extends TestCase
{
    private function conn(string $id, bool $fail = false, bool $throw = false): FakeConnection
    {
        return new FakeConnection($id, $fail, $throw);
    }

    public function testAddAndBroadcastHundredConnections(): void
    {
        $registry = new ConnectionRegistry();
        $connections = [];
        for ($i = 0; $i < 100; $i++) {
            $connection = $this->conn('c' . $i);
            $registry->add($connection);
            $connections[] = $connection;
        }

        self::assertSame(100, $registry->count());
        self::assertSame(100, $registry->broadcast('hello'));
        foreach ($connections as $connection) {
            self::assertSame(['hello'], $connection->sent);
        }
    }

    public function testSendToUidHitsAllDevicesOfSameUser(): void
    {
        $registry = new ConnectionRegistry();
        $registry->add($this->conn('a'), 'u1');
        $registry->add($this->conn('b'), 'u1');
        $registry->add($this->conn('c'), 'u2');

        self::assertSame(['a', 'b'], $registry->idsOfUid('u1'));
        self::assertSame(2, $registry->sendToUid('u1', 'hi'));
        self::assertSame(0, $registry->sendToUid('nobody', 'hi'));
    }

    public function testRemoveUnbindsUidAndGroup(): void
    {
        $registry = new ConnectionRegistry();
        $registry->add($this->conn('a'), 'u1');
        $registry->bindGroup('room', 'a');

        $registry->remove('a');

        self::assertSame(0, $registry->count());
        self::assertSame([], $registry->idsOfUid('u1'));
        self::assertSame([], $registry->idsOfGroup('room'));
        self::assertSame(0, $registry->sendToUid('u1', 'x'));
        self::assertFalse($registry->sendToId('a', 'x'));
    }

    public function testGroupSendCountsOnlyLiveConnections(): void
    {
        $registry = new ConnectionRegistry();
        $registry->add($this->conn('a'));
        $registry->add($this->conn('b'));
        $registry->add($this->conn('c'));
        $registry->bindGroup('room', 'a');
        $registry->bindGroup('room', 'b');

        self::assertSame(2, $registry->sendToGroup('room', 'msg'));
        self::assertSame(['a', 'b'], $registry->idsOfGroup('room'));
        self::assertSame(['room'], $registry->groupsOf('a'));

        $registry->unbindGroup('room', 'a');
        self::assertSame(1, $registry->sendToGroup('room', 'msg'));
    }

    public function testFailingConnectionDoesNotBreakBroadcast(): void
    {
        $registry = new ConnectionRegistry();
        $ok = $this->conn('ok');
        $registry->add($this->conn('broken', fail: true));
        $registry->add($this->conn('throws', throw: true));
        $registry->add($ok);

        self::assertSame(1, $registry->broadcast('x'));
        self::assertSame(['x'], $ok->sent);
    }

    public function testRebindUidClearsOldIndex(): void
    {
        $registry = new ConnectionRegistry();
        $registry->add($this->conn('a'), 'u1');

        self::assertTrue($registry->bindUid('a', 'u2'));

        self::assertSame([], $registry->idsOfUid('u1'));
        self::assertSame(['a'], $registry->idsOfUid('u2'));
        self::assertSame('u2', $registry->uidOf('a'));
    }

    public function testDuplicateAddReplacesWithoutLeakingIndex(): void
    {
        $registry = new ConnectionRegistry();
        $registry->add($this->conn('a'), 'u1');
        $registry->add($this->conn('a'), 'u2');

        self::assertSame(1, $registry->count());
        self::assertSame([], $registry->idsOfUid('u1'));
        self::assertSame(['a'], $registry->idsOfUid('u2'));
    }

    public function testCloseRemovesConnection(): void
    {
        $registry = new ConnectionRegistry();
        $connection = $this->conn('a');
        $registry->add($connection);

        $registry->close('a');

        self::assertTrue($connection->closed);
        self::assertFalse($registry->has('a'));
        self::assertSame(0, $registry->closeAll());
    }

    public function testWebSocketPathMatching(): void
    {
        $listener = new WebSocketListener('/ws', new EchoWebSocketHandler(), new ConnectionRegistry());

        self::assertTrue($listener->matchesPath('/ws', 'WebSocket'));
        self::assertTrue($listener->matchesPath('/ws?uid=42', 'websocket'));
        self::assertFalse($listener->matchesPath('/ws', ''));
        self::assertFalse($listener->matchesPath('/api/test/random', 'websocket'));
        self::assertFalse($listener->matchesPath('/ws/extra', 'websocket'));
    }
}

/** 只用于本测试的连接桩：可配置失败/抛异常，记录收到的数据 */
final class FakeConnection implements ConnectionInterface
{
    public bool $closed = false;

    /** @var list<string> */
    public array $sent = [];

    public function __construct(
        private readonly string $connectionId,
        private readonly bool $fail = false,
        private readonly bool $throw = false,
    ) {
    }

    public function id(): string
    {
        return $this->connectionId;
    }

    public function send(string $data): bool
    {
        if ($this->throw) {
            throw new \RuntimeException('write failed');
        }
        if ($this->fail) {
            return false;
        }
        $this->sent[] = $data;

        return true;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

/** WS 回调桩：只满足接口，测试只用到 matchesPath */
final class EchoWebSocketHandler implements \TypePhpSkeleton\Contracts\WebSocketHandlerInterface
{
    public function onOpen(ConnectionInterface $connection): void
    {
    }

    public function onMessage(ConnectionInterface $connection, string $data): void
    {
    }

    public function onClose(ConnectionInterface $connection): void
    {
    }
}
