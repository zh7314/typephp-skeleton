<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Server\Tcp\FrameDecoder;
use TypePhpSkeleton\Server\Tcp\FrameTooLargeException;

/**
 * D3：拆帧器的半包 / 粘包 / 超限 / 编码往返。
 */
final class FrameDecoderTest extends TestCase
{
    public function testLineSplitsStickyFramesAndKeepsPartial(): void
    {
        $decoder = new FrameDecoder(FrameDecoder::PROTOCOL_LINE);

        self::assertSame(['a', 'b'], $decoder->feed("a\nb\n"));
        self::assertSame([], $decoder->feed('par'));
        self::assertSame(3, $decoder->pending());
        self::assertSame(['partial'], $decoder->feed("tial\n"));
        self::assertSame(0, $decoder->pending());
    }

    public function testLineStripsCarriageReturnAndAcceptsEmptyFrame(): void
    {
        $decoder = new FrameDecoder(FrameDecoder::PROTOCOL_LINE);

        self::assertSame(['ping'], $decoder->feed("ping\r\n"));
        self::assertSame([''], $decoder->feed("\n"));
    }

    public function testLineRejectsOversizedFrame(): void
    {
        $decoder = new FrameDecoder(FrameDecoder::PROTOCOL_LINE, 8);
        $this->expectException(FrameTooLargeException::class);
        $decoder->feed(str_repeat('x', 9) . "\n");
    }

    public function testLengthPrefixHandlesHalfPacketAndMultipleFrames(): void
    {
        $decoder = new FrameDecoder(FrameDecoder::PROTOCOL_LENGTH_PREFIX);

        $packet = pack('N', 5) . 'hello' . pack('N', 2) . 'ok';
        // 前 7 字节：长度头 + 2 字节负载，不够一帧
        self::assertSame([], $decoder->feed(substr($packet, 0, 7)));
        self::assertSame(['hello', 'ok'], $decoder->feed(substr($packet, 7)));
    }

    public function testLengthPrefixRejectsOversizedHeader(): void
    {
        $decoder = new FrameDecoder(FrameDecoder::PROTOCOL_LENGTH_PREFIX, 16);
        $this->expectException(FrameTooLargeException::class);
        $decoder->feed(pack('N', 17) . 'x');
    }

    public function testEncodeRoundTripsBothProtocols(): void
    {
        $line = new FrameDecoder(FrameDecoder::PROTOCOL_LINE);
        self::assertSame("hi\n", $line->encode('hi'));
        self::assertSame(['hi'], $line->feed($line->encode('hi')));

        $prefix = new FrameDecoder(FrameDecoder::PROTOCOL_LENGTH_PREFIX);
        self::assertSame(pack('N', 3) . 'abc', $prefix->encode('abc'));
        self::assertSame(['abc'], $prefix->feed($prefix->encode('abc')));
    }

    public function testUnknownProtocolRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FrameDecoder('carrier-pigeon');
    }
}
