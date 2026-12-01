<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Config\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\EnvOverride;

final class EnvOverrideTest extends TestCase
{
    public function testBoolParsing(): void
    {
        self::assertTrue(EnvOverride::cast('1', false));
        self::assertTrue(EnvOverride::cast('TRUE', false));
        self::assertTrue(EnvOverride::cast(' on ', false));
        self::assertFalse(EnvOverride::cast('0', true));
        self::assertFalse(EnvOverride::cast('off', true));
        self::assertFalse(EnvOverride::cast('n', true));
    }

    public function testInvalidBoolKeepsCurrent(): void
    {
        self::assertTrue(EnvOverride::cast('maybe', true));
        self::assertFalse(EnvOverride::cast('maybe', false));
    }

    public function testIntAndFloat(): void
    {
        self::assertSame(16, EnvOverride::cast('16', 4));
        self::assertSame(4, EnvOverride::cast('abc', 4), '非数字保留原值，不静默变 0');
        self::assertSame(2.5, EnvOverride::cast('2.5', 1.0));
        self::assertSame(1.0, EnvOverride::cast('x', 1.0));
    }

    public function testArrayFromJson(): void
    {
        self::assertSame(['a' => 1], EnvOverride::cast('{"a":1}', ['b' => 2]));
        self::assertSame(['b' => 2], EnvOverride::cast('not json', ['b' => 2]));
    }

    public function testStringPassesThrough(): void
    {
        self::assertSame('Asia/Tokyo', EnvOverride::cast('Asia/Tokyo', 'Asia/Shanghai'));
    }
}
