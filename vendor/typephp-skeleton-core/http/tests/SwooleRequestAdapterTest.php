<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\UploadedFileInterface;
use TypePhpSkeleton\Http\SwooleRequestAdapter;

/**
 * 适配器映射规则单测（不依赖 swoole 扩展）；真实 Swoole 请求的往返验证在容器内用 curl 做。
 */
final class SwooleRequestAdapterTest extends TestCase
{
    public function testFlattenNestsArrayKeys(): void
    {
        $flat = SwooleRequestAdapter::flatten([
            'q' => 'a',
            'tags' => ['x', 'y'],
            'filter' => ['role' => 'admin', 'ids' => [1, 2]],
        ]);

        self::assertSame('a', $flat['q']);
        self::assertSame('x', $flat['tags[0]']);
        self::assertSame('y', $flat['tags[1]']);
        self::assertSame('admin', $flat['filter[role]']);
        self::assertSame('2', $flat['filter[ids][1]']);
    }

    public function testHeadersAreLowercasedAndJoined(): void
    {
        $headers = SwooleRequestAdapter::headers([
            'Host' => 'example.com',
            'X-Trace-Id' => 'abc123',
            'Accept' => ['text/html', 'application/json'],
        ]);

        self::assertSame('example.com', $headers['host']);
        self::assertSame('abc123', $headers['x-trace-id']);
        self::assertSame('text/html, application/json', $headers['accept']);
    }

    public function testFilesMapsSingleAndMultiple(): void
    {
        $files = SwooleRequestAdapter::files([
            'avatar' => [
                'name' => 'a.png',
                'type' => 'image/png',
                'tmp_name' => '/tmp/php1',
                'error' => UPLOAD_ERR_OK,
                'size' => 42,
            ],
            'photos' => [
                0 => [
                    'name' => 'p0.jpg',
                    'type' => 'image/jpeg',
                    'tmp_name' => '/tmp/php2',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 7,
                ],
                1 => [
                    'name' => 'p1.jpg',
                    'type' => 'image/jpeg',
                    'tmp_name' => '/tmp/php3',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 8,
                ],
            ],
        ]);

        self::assertArrayHasKey('avatar', $files);
        self::assertInstanceOf(UploadedFileInterface::class, $files['avatar']);
        self::assertSame('a.png', $files['avatar']->getClientFilename());
        self::assertSame(42, $files['avatar']->getSize());
        self::assertSame('p0.jpg', $files['photos[0]']->getClientFilename());
        self::assertSame(8, $files['photos[1]']->getSize());
    }
}
