<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\Response;

final class ResponseTest extends TestCase
{
    public function testJsonWrapsCodeAndData(): void
    {
        $response = Response::json(['id' => 7]);
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->status);
        self::assertSame(0, $decoded['code']);
        self::assertSame(['id' => 7], $decoded['data']);
        self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type']);
    }

    public function testJsonKeepsChineseUnescaped(): void
    {
        self::assertStringContainsString('已就绪', Response::json('已就绪')->body);
    }

    public function testErrorUsesStatusAsCode(): void
    {
        $response = Response::error('boom', 500);
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(500, $response->status);
        self::assertSame(500, $decoded['code']);
        self::assertSame('boom', $decoded['message']);
    }

    public function testWithHeaderKeepsOriginalImmutable(): void
    {
        $original = Response::text('ok');
        $patched = $original->withHeader('X-Trace', 't1');

        self::assertArrayNotHasKey('X-Trace', $original->headers);
        self::assertSame('t1', $patched->headers['X-Trace']);
        self::assertSame('text/plain; charset=utf-8', $patched->headers['Content-Type']);
        self::assertSame(200, $patched->status);
    }

    public function testWithStatusKeepsBodyAndHeaders(): void
    {
        $response = Response::html('<p>hi</p>')->withStatus(201);

        self::assertSame(201, $response->status);
        self::assertSame('<p>hi</p>', $response->body);
        self::assertSame('text/html; charset=utf-8', $response->headers['Content-Type']);
    }

    public function testRedirect(): void
    {
        $response = Response::redirect('/login', 302);

        self::assertSame(302, $response->status);
        self::assertSame('/login', $response->headers['Location']);
        self::assertSame('', $response->body);
    }

    public function testFileReturnsPathWithoutReadingContent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'tpc');
        self::assertIsString($path);
        file_put_contents($path, 'hello');
        try {
            $response = Response::file($path, 'text/plain; charset=utf-8');
            self::assertSame(200, $response->status);
            // 零拷贝：内容不进 body，交给写出层的 sendfile
            self::assertSame('', $response->body);
            self::assertSame($path, $response->file);
            self::assertSame('5', $response->headers['Content-Length']);
        } finally {
            unlink($path);
        }
    }

    public function testMissingFileIs404(): void
    {
        $response = Response::file(sys_get_temp_dir() . '/definitely-missing-file.txt');

        self::assertSame(404, $response->status);
    }
}
