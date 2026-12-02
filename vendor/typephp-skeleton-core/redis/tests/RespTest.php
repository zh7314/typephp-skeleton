<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Redis\Exception\IncompleteReply;
use TypePhpSkeleton\Redis\Resp;
use TypePhpSkeleton\Redis\RespError;
use TypePhpSkeleton\Redis\RespReader;

/**
 * RESP2 编解码单测：不连任何服务，纯字符串进、字符串出。
 *
 * 这里错了就是全线错——0.0 秒能跑完的用例，挡的是「协议少个 CRLF 导致整站 Redis 超时」。
 */
final class RespTest extends TestCase
{
    public function testEncodeBasicCommand(): void
    {
        self::assertSame("*2\r\n$3\r\nGET\r\n$1\r\nk\r\n", Resp::encode(['GET', 'k']));
    }

    public function testEncodeUsesByteLength(): void
    {
        // 「键」是 3 字节 UTF-8；用 mb_strlen 会算成 1，协议直接错位
        $encoded = Resp::encode(['SET', '键', '值']);

        self::assertStringContainsString('$3' . "\r\n" . '键', $encoded);
        self::assertStringContainsString('$3' . "\r\n" . '值', $encoded);
    }

    public function testEncodeRejectsEmptyCommand(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Resp::encode([]);
    }

    public function testDecodeSimpleString(): void
    {
        $reader = new RespReader("+OK\r\n");
        self::assertSame('OK', $reader->read());
        self::assertSame(5, $reader->consumed());
    }

    public function testDecodeIntegerAndBulkAndNil(): void
    {
        self::assertSame(42, (new RespReader(":42\r\n"))->read());
        self::assertSame('hello', (new RespReader("\$5\r\nhello\r\n"))->read());
        self::assertNull((new RespReader("\$-1\r\n"))->read());
    }

    public function testDecodeError(): void
    {
        $value = (new RespReader("-ERR unknown command\r\n"))->read();

        self::assertInstanceOf(RespError::class, $value);
        self::assertSame('ERR unknown command', $value->message);
    }

    public function testDecodeNestedArray(): void
    {
        $payload = "*2\r\n\$1\r\na\r\n*2\r\n:1\r\n:2\r\n";
        $value = (new RespReader($payload))->read();

        self::assertSame(['a', [1, 2]], $value);
    }

    public function testDecodeNilArray(): void
    {
        self::assertNull((new RespReader("*-1\r\n"))->read());
    }

    public function testIncompleteBulkRaisesIncomplete(): void
    {
        // 声明 5 字节，只给了 3 字节：必须抛 IncompleteReply 让连接层继续读
        $this->expectException(IncompleteReply::class);
        (new RespReader("\$5\r\nhel"))->read();
    }

    public function testIncompleteArrayRaisesIncomplete(): void
    {
        $this->expectException(IncompleteReply::class);
        (new RespReader("*2\r\n\$1\r\na\r\n"))->read();
    }

    public function testUnknownPrefixRaises(): void
    {
        $this->expectException(\TypePhpSkeleton\Redis\Exception\RedisException::class);
        (new RespReader("?weird\r\n"))->read();
    }
}
