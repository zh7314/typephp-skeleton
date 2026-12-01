<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Schema\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Schema\ServerVersion;

/**
 * 版本解析与能力矩阵（B6 的地基）。
 *
 * 这些断言直接决定 `information_schema` 的 SELECT 里能写哪些列：
 * 5.7 多写 `IS_VISIBLE` 就是 `1054`，所以能力位判错 = 整个元数据浏览 500。
 */
final class ServerVersionTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: int, 2: int, 3: int, 4: string}> */
    public static function versionProvider(): iterable
    {
        yield 'mysql 5.7 with suffix' => ['5.7.44-log', 5, 7, 44, '5.7'];
        yield 'mysql 8.0 distro suffix' => ['8.0.36-0ubuntu0.22.04.1', 8, 0, 36, '8.0'];
        yield 'mysql 8.4 lts' => ['8.4.7', 8, 4, 7, '8.4'];
        yield 'mysql 9.0' => ['9.0.1', 9, 0, 1, '9.0'];
        yield 'mysql 9.x future' => ['9.3.0', 9, 3, 0, '9.3'];
        yield 'mariadb disguise prefix' => ['5.5.5-10.11.6-MariaDB-1:10.11.6+maria~ubu2204', 10, 11, 6, 'MariaDB'];
        yield 'garbage' => ['unknown-build', 0, 0, 0, 'unknown'];
    }

    #[DataProvider('versionProvider')]
    public function testParse(string $raw, int $major, int $minor, int $patch, string $family): void
    {
        $version = ServerVersion::parse($raw);

        self::assertSame($major, $version->major, 'major: ' . $raw);
        self::assertSame($minor, $version->minor, 'minor: ' . $raw);
        self::assertSame($patch, $version->patch, 'patch: ' . $raw);
        self::assertSame($family, $version->family(), 'family: ' . $raw);
    }

    public function testAtLeast(): void
    {
        $v = ServerVersion::parse('8.0.13');

        self::assertTrue($v->atLeast(8));
        self::assertTrue($v->atLeast(8, 0));
        self::assertTrue($v->atLeast(8, 0, 13));
        self::assertFalse($v->atLeast(8, 0, 14));
        self::assertFalse($v->atLeast(8, 1));
        self::assertFalse($v->atLeast(9));
    }

    /**
     * 能力矩阵就是「MySQL 版本 → 能读哪些列」的对照表。
     *
     * | 版本 | IS_VISIBLE | EXPRESSION | SRS_ID | CHECK |
     * |---|---|---|---|---|
     * | 5.7.44 | ✗ | ✗ | ✗ | ✗ |
     * | 8.0.12 | ✓ | ✗ | ✗ | ✗ |
     * | 8.0.16 | ✓ | ✓ | ✓ | ✓ |
     * | 9.0.1  | ✓ | ✓ | ✓ | ✓ |
     * | MariaDB 10.11 | ✗ | ✗ | ✗ | ✗ |
     *
     * @return iterable<string, array{0: string, 1: bool, 2: bool, 3: bool, 4: bool}>
     */
    public static function capabilityProvider(): iterable
    {
        yield '5.7.44' => ['5.7.44', false, false, false, false];
        yield '8.0.12' => ['8.0.12', true, false, false, false];
        yield '8.0.13' => ['8.0.13', true, true, true, false];
        yield '8.0.36' => ['8.0.36', true, true, true, true];
        yield '9.0.1' => ['9.0.1', true, true, true, true];
        yield 'mariadb 10.11' => ['10.11.6-MariaDB', false, false, false, false];
    }

    #[DataProvider('capabilityProvider')]
    public function testCapabilities(string $raw, bool $visibility, bool $functional, bool $srs, bool $check): void
    {
        $v = ServerVersion::parse($raw);

        self::assertSame($visibility, $v->supportsIndexVisibility(), 'IS_VISIBLE: ' . $raw);
        self::assertSame($functional, $v->supportsFunctionalIndex(), 'EXPRESSION: ' . $raw);
        self::assertSame($srs, $v->supportsColumnSrsId(), 'SRS_ID: ' . $raw);
        self::assertSame($check, $v->supportsCheckConstraints(), 'CHECK: ' . $raw);
    }

    public function testMariaDbFlagIsDetectedEvenWhenVersionLooksLikeMysql(): void
    {
        $v = ServerVersion::parse('10.4.28-MariaDB');

        self::assertTrue($v->mariaDb);
        self::assertSame('MariaDB', $v->family());
    }
}
