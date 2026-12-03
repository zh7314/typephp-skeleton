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

    /** 超过压缩阈值、但不是天文数字的 body（阈值本身会调，测试跟着常量走） */
    private function bigBody(): string
    {
        return str_repeat('x', SwooleResponseWriter::COMPRESS_MIN_BYTES + 1);
    }

    public function testCompressEligibleJson(): void
    {
        self::assertTrue(
            SwooleResponseWriter::shouldCompress(200, $this->bigBody(), $this->jsonHeaders(), 'gzip, deflate')
        );
    }

    public function testSkipWhenClientDoesNotAcceptGzip(): void
    {
        self::assertFalse(
            SwooleResponseWriter::shouldCompress(200, $this->bigBody(), $this->jsonHeaders(), 'br')
        );
        self::assertFalse(
            SwooleResponseWriter::shouldCompress(200, $this->bigBody(), $this->jsonHeaders(), 'gzip;q=0')
        );
    }

    public function testSkipSmallBody(): void
    {
        self::assertFalse(SwooleResponseWriter::shouldCompress(200, 'tiny', $this->jsonHeaders(), 'gzip'));
        // 边界：恰好等于阈值时算「够大」（判定是 `< 阈值` 才跳过）
        self::assertTrue(SwooleResponseWriter::shouldCompress(
            200,
            str_repeat('x', SwooleResponseWriter::COMPRESS_MIN_BYTES),
            $this->jsonHeaders(),
            'gzip'
        ));
    }

    public function testSkipBinaryType(): void
    {
        self::assertFalse(SwooleResponseWriter::shouldCompress(
            200,
            $this->bigBody(),
            ['Content-Type' => 'image/png'],
            'gzip'
        ));
    }

    public function testSkipNon2xxAndAlreadyEncoded(): void
    {
        self::assertFalse(SwooleResponseWriter::shouldCompress(304, '', $this->jsonHeaders(), 'gzip'));
        self::assertFalse(SwooleResponseWriter::shouldCompress(
            200,
            $this->bigBody(),
            ['Content-Type' => 'text/html', 'Content-Encoding' => 'gzip'],
            'gzip'
        ));
    }
}
