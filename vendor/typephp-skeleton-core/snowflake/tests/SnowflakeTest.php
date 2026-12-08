<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Snowflake\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Snowflake\Snowflake;

final class SnowflakeTest extends TestCase
{
    public function testGeneratesUniqueIncreasingIds(): void
    {
        $snowflake = new Snowflake(1704067200000, 7);

        $previous = 0;
        $seen = [];
        for ($i = 0; $i < 1000; $i++) {
            $id = $snowflake->next();
            self::assertGreaterThan($previous, $id);
            self::assertArrayNotHasKey($id, $seen);
            $seen[$id] = true;
            $previous = $id;
        }
    }

    public function testParseRoundTrip(): void
    {
        $snowflake = new Snowflake(1704067200000, 9);
        $id = $snowflake->next();
        $parsed = $snowflake->parse($id);

        self::assertSame(9, $parsed['worker_id']);
        self::assertGreaterThanOrEqual(1704067200000, $parsed['timestamp_ms']);
        self::assertSame($id & 4095, $parsed['sequence']);
    }

    public function testDifferentWorkersDoNotCollide(): void
    {
        $a = new Snowflake(1704067200000, 1);
        $b = new Snowflake(1704067200000, 2);

        self::assertNotSame($a->next(), $b->next());
    }

    public function testRejectsInvalidWorkerId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Snowflake(1704067200000, 1024);
    }
}
