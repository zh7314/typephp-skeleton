<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Socket\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Socket\Protocol\Command;
use TypePhpSkeleton\Socket\Protocol\CommandRouter;
use TypePhpSkeleton\Socket\Protocol\Frame;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;
use TypePhpSkeleton\Socket\SocketConfig;

final class ProtocolTest extends TestCase
{
    public function testFrameRoundTrip(): void
    {
        $frame = new Frame(cmd: 'msg.send', reqId: 'r1', data: ['text' => '你好']);
        $decoded = Frame::decode($frame->encode());

        self::assertNotNull($decoded);
        self::assertSame('msg.send', $decoded->cmd);
        self::assertSame('r1', $decoded->reqId);
        self::assertSame('你好', $decoded->data['text']);
    }

    public function testFrameRejectsInvalidInput(): void
    {
        self::assertNull(Frame::decode('not-json'));
        self::assertNull(Frame::decode('{"req_id":"x"}'));
        self::assertNull(Frame::decode('{"cmd":""}'));
    }

    public function testErrorFrameUsesErrorCommandAndCode(): void
    {
        $frame = Command::unauthorized('r2');

        self::assertSame(Command::ERROR, $frame->cmd);
        self::assertSame(Command::CODE_UNAUTHORIZED, $frame->code);
        self::assertSame('r2', $frame->reqId);
    }

    public function testCommandRouterRegistersAndResolves(): void
    {
        $router = new CommandRouter(['ping' => static fn (): string => 'pong']);
        $router->register('msg.send', static fn (): string => 'sent');

        self::assertTrue($router->has('ping'));
        self::assertTrue($router->has('msg.send'));
        self::assertFalse($router->has('nope'));
        self::assertSame(['ping', 'msg.send'], $router->commands());

        $handler = $router->resolve('ping');
        self::assertNotNull($handler);
        self::assertSame('pong', $handler());
    }

    public function testSocketKeysAreNamespaced(): void
    {
        self::assertSame('socket:ticket:abc', SocketKeys::ticket('abc'));
        self::assertSame('socket:presence:42', SocketKeys::presence('42'));
        self::assertSame('socket:push:node#1', SocketKeys::pushChannel('node#1'));
        self::assertSame('socket:offline:42', SocketKeys::offline('42'));
    }

    public function testNodeIdFor(): void
    {
        self::assertSame('gateway#2', SocketConfig::nodeIdFor('gateway', 2));
        self::assertStringEndsWith('#3', SocketConfig::nodeIdFor('', 3));
    }
}
