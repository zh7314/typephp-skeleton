<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Cache\ArrayStore;
use TypePhpSkeleton\Cache\Exception\InvalidCacheKey;
use TypePhpSkeleton\Cache\Exception\InvalidCacheValue;

/**
 * ArrayStore 纯单测：类型往返、TTL、计数器、前缀隔离、非法输入。
 */
final class ArrayStoreTest extends TestCase
{
    private ArrayStore $store;

    protected function setUp(): void
    {
        $this->store = new ArrayStore('t:');
    }

    public function testRoundTripsEverySupportedType(): void
    {
        $this->store->set('int', 42);
        $this->store->set('float', 1.0);
        $this->store->set('true', true);
        $this->store->set('false', false);
        $this->store->set('null', null);
        $this->store->set('string', '中文 b:1 a:[] 123');
        $this->store->set('array', ['a' => 1, 'b' => ['c' => 1.5, 'd' => null], 'e' => '中文']);

        self::assertSame(42, $this->store->get('int'));
        self::assertSame(1.0, $this->store->get('float'));
        self::assertTrue($this->store->get('true'));
        self::assertFalse($this->store->get('false'));
        self::assertNull($this->store->get('null'));
        // 未命中与「命中 null」必须能区分
        self::assertSame('fallback', $this->store->get('null-not-exists', 'fallback'));
        self::assertSame('中文 b:1 a:[] 123', $this->store->get('string'));
        self::assertSame(['a' => 1, 'b' => ['c' => 1.5, 'd' => null], 'e' => '中文'], $this->store->get('array'));
    }

    public function testMissingKeyReturnsDefault(): void
    {
        self::assertSame('d', $this->store->get('nope', 'd'));
        self::assertFalse($this->store->has('nope'));
    }

    public function testDeleteAndClear(): void
    {
        $this->store->set('a', 1);
        $this->store->set('b', 2);

        self::assertTrue($this->store->delete('a'));
        self::assertFalse($this->store->delete('a'));
        self::assertFalse($this->store->has('a'));
        self::assertTrue($this->store->has('b'));

        self::assertTrue($this->store->clear());
        self::assertFalse($this->store->has('b'));
        self::assertSame(0, $this->store->count());
    }

    public function testTtlExpires(): void
    {
        $this->store->set('ttl', 'v', 1);
        self::assertSame('v', $this->store->get('ttl'));

        sleep(1);

        self::assertNull($this->store->get('ttl'));
        self::assertFalse($this->store->has('ttl'));
    }

    public function testForeverSurvivesExpiryWindow(): void
    {
        self::assertTrue($this->store->forever('forever', 'v'));
        sleep(1);
        self::assertSame('v', $this->store->get('forever'));
    }

    public function testIncrementDecrement(): void
    {
        self::assertSame(5, $this->store->increment('n', 5));
        self::assertSame(6, $this->store->increment('n'));
        self::assertSame(4, $this->store->decrement('n', 2));
        self::assertSame(4, $this->store->get('n'));

        // 未命中从 0 起算
        self::assertSame(-3, $this->store->decrement('neg', 3));
    }

    public function testIncrementKeepsTtl(): void
    {
        $this->store->set('n', 1, 1);
        self::assertSame(2, $this->store->increment('n'));

        sleep(1);

        // TTL 是「第一次写入时定的」，自增不续期
        self::assertNull($this->store->get('n'));
    }

    public function testPrefixIsolatesStores(): void
    {
        $other = new ArrayStore('o:');
        $this->store->set('k', 'mine');
        $other->set('k', 'theirs');

        self::assertSame('mine', $this->store->get('k'));
        self::assertSame('theirs', $other->get('k'));
    }

    public function testRejectsEmptyAndOverlongKeys(): void
    {
        $this->expectException(InvalidCacheKey::class);
        $this->store->get('');
    }

    public function testRejectsOverlongKey(): void
    {
        $this->expectException(InvalidCacheKey::class);
        $this->store->set(str_repeat('x', 200), 1);
    }

    public function testRejectsObjects(): void
    {
        $this->expectException(InvalidCacheValue::class);
        $this->store->set('obj', new \stdClass());
    }
}
