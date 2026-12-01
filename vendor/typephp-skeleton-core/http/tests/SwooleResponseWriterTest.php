<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Http\SwooleResponseWriter;

/**
 * 压缩协商规则单测（不接触 Swoole 响应对象）。
 */
final class SwooleResponseWriterTest extends TestCase
{
    /** @return array<string, string> */
    private function jsonHeaders(): array
    {
        return ['Content-Type' => 'application/json; charset=utf-8'];
    }

    public function testCompressEligibleJson(): void
    {
        self::assertTrue(
            SwooleResponseWriter::shouldCompress(200, str_repeat('x', 2048), $this->jsonHeaders(), 'gzip, deflate')
        );
    }

    public function testSkipWhenClientDoesNotAcceptGzip(): void
    {
        self::assertFalse(
            SwooleResponseWriter::shouldCompress(200, str_repeat('x', 2048), $this->jsonHeaders(), 'br')
        );
        self::assertFalse(
            SwooleResponseWriter::shouldCompress(200, str_repeat('x', 2048), $this->jsonHeaders(), 'gzip;q=0')
        );
    }

    public function testSkipSmallBody(): void
    {
        self::assertFalse(SwooleResponseWriter::shouldCompress(200, 'tiny', $this->jsonHeaders(), 'gzip'));
    }

    public function testSkipBinaryType(): void
    {
        self::assertFalse(SwooleResponseWriter::shouldCompress(
            200,
            str_repeat('x', 4096),
            ['Content-Type' => 'image/png'],
            'gzip'
        ));
    }

    public function testSkipNon2xxAndAlreadyEncoded(): void
    {
        self::assertFalse(SwooleResponseWriter::shouldCompress(304, '', $this->jsonHeaders(), 'gzip'));
        self::assertFalse(SwooleResponseWriter::shouldCompress(
            200,
            str_repeat('x', 4096),
            ['Content-Type' => 'text/html', 'Content-Encoding' => 'gzip'],
            'gzip'
        ));
    }
}
