<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\TcpHandlerInterface;
use TypePhpSkeleton\Server\Tcp\FrameDecoder;
use TypePhpSkeleton\Server\Tcp\TcpConfig;

/**
 * D3：配置装配与回显回调的契约（不启监听，避免单测占端口）。
 */
final class TcpConfigTest extends TestCase
{
    public function testDefaultsAndEnableSwitch(): void
    {
        $config = new TcpConfig();

        self::assertTrue($config->isEnabled());
        self::assertSame(FrameDecoder::PROTOCOL_LINE, $config->protocol);

        self::assertFalse((new TcpConfig(enabled: false))->isEnabled());
        self::assertFalse((new TcpConfig(port: 0))->isEnabled());
    }

    public function testHandlerContractAllowsNoReply(): void
    {
        $handler = new class () implements TcpHandlerInterface {
            public function handle(string $frame, string $connectionId): ?string
            {
                return $frame === 'quit' ? null : 'echo:' . $frame;
            }
        };

        self::assertSame('echo:x', $handler->handle('x', 'c1'));
        self::assertNull($handler->handle('quit', 'c1'));
    }
}
