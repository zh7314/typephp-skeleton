<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Cache\Exception\InvalidCacheKey;
use TypePhpSkeleton\Cache\FileStore;

/**
 * FileStore 单测：真实落盘到临时目录，覆盖跨实例读取、TTL、损坏文件、清理。
 *
 * 每个用例一个独立目录（`sys_get_temp_dir()` 下随机名），tearDown 递归删除，
 * 不污染项目里的 runtime/。
 */
final class FileStoreTest extends TestCase
{
    private string $directory;

    private FileStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'typephp-cache-' . bin2hex(random_bytes(6));
        $this->store = new FileStore($this->directory, 't:');
    }

    protected function tearDown(): void
    {
        $this->store->clear();
        if (is_dir($this->directory)) {
            @rmdir($this->directory);
        }
    }

    public function testRoundTripsEverySupportedType(): void
    {
        $this->store->set('int', 42);
        $this->store->set('float', 1.0);
        $this->store->set('true', true);
        $this->store->set('false', false);
        $this->store->set('null', null);
        $this->store->set('string', '中文 b:1 a:[] 123');
        $this->store->set('array', ['a' => 1, 'b' => ['c' => 1.5], 'e' => '中文']);

        self::assertSame(42, $this->store->get('int'));
        self::assertSame(1.0, $this->store->get('float'));
        self::assertTrue($this->store->get('true'));
        self::assertFalse($this->store->get('false'));
        self::assertNull($this->store->get('null'));
        self::assertSame('fallback', $this->store->get('absent', 'fallback'));
        self::assertSame('中文 b:1 a:[] 123', $this->store->get('string'));
        self::assertSame(['a' => 1, 'b' => ['c' => 1.5], 'e' => '中文'], $this->store->get('array'));
    }

    public function testSecondInstanceReadsWhatFirstWrote(): void
    {
        $this->store->set('shared', ['v' => 1], 60);

        $second = new FileStore($this->directory, 't:');

        self::assertSame(['v' => 1], $second->get('shared'));
    }

    public function testDeleteAndClear(): void
    {
        $this->store->set('a', 1);
        $this->store->set('b', 2);

        self::assertTrue($this->store->has('a'));
        self::assertTrue($this->store->delete('a'));
        self::assertFalse($this->store->delete('a'));
        self::assertFalse($this->store->has('a'));

        self::assertTrue($this->store->clear());
        self::assertFalse($this->store->has('b'));
        self::assertSame([], glob($this->directory . '/*.cache'));
    }

    public function testTtlExpiresAndFileIsRemoved(): void
    {
        $this->store->set('ttl', 'v', 1);
        self::assertSame('v', $this->store->get('ttl'));

        sleep(1);

        self::assertNull($this->store->get('ttl'));
        self::assertFalse($this->store->has('ttl'));
        self::assertSame([], glob($this->directory . '/*.cache'));
    }

    public function testIncrementDecrement(): void
    {
        self::assertSame(5, $this->store->increment('n', 5));
        self::assertSame(6, $this->store->increment('n'));
        self::assertSame(4, $this->store->decrement('n', 2));
        self::assertSame(4, $this->store->get('n'));
    }

    public function testIncrementPreservesRemainingTtl(): void
    {
        $this->store->set('n', 1, 10);
        self::assertSame(2, $this->store->increment('n'));

        // 10 秒的 TTL 自增之后仍然是 10 秒量级，不该被重置成永久
        self::assertTrue($this->store->has('n'));
        $file = glob($this->directory . '/*.cache');
        self::assertIsArray($file);
        $body = (string) file_get_contents($file[0]);
        $expireAt = (int) substr($body, 0, (int) strpos($body, "\n"));
        self::assertGreaterThan(time(), $expireAt);
    }

    public function testCorruptedFileFallsBackToDefault(): void
    {
        $this->store->set('bad', 'v');

        $files = glob($this->directory . '/*.cache');
        self::assertIsArray($files);
        file_put_contents($files[0], "0\ngarbage-without-tag");

        self::assertSame('fallback', $this->store->get('bad', 'fallback'));
    }

    public function testCreatesNestedDirectory(): void
    {
        $nested = $this->directory . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b';
        $store = new FileStore($nested, 't:');

        self::assertTrue($store->set('k', 'v'));
        self::assertSame('v', $store->get('k'));
        $store->clear();
        @rmdir($nested);
        @rmdir(dirname($nested));
    }

    public function testRejectsEmptyKey(): void
    {
        $this->expectException(InvalidCacheKey::class);
        $this->store->set('', 1);
    }
}
