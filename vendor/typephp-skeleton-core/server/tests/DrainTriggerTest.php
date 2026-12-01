<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Server\DrainTrigger;

/**
 * 排水触发器的轮询逻辑（不依赖 swoole 定时器，直接调 poll()）。
 */
final class DrainTriggerTest extends TestCase
{
    private string $flag;

    protected function setUp(): void
    {
        $this->flag = sys_get_temp_dir() . '/tpc-drain-' . bin2hex(random_bytes(6)) . '.flag';
    }

    protected function tearDown(): void
    {
        @unlink($this->flag);
    }

    public function testDoesNothingWhenFlagMissing(): void
    {
        $trigger = new DrainTrigger($this->flag);
        $called = 0;

        self::assertFalse($trigger->poll(static function () use (&$called): void {
            $called++;
        }));
        self::assertSame(0, $called);
        self::assertFalse($trigger->isFired());
    }

    public function testFiresOnceAndRemovesFlag(): void
    {
        $trigger = new DrainTrigger($this->flag);
        file_put_contents($this->flag, '1');
        $called = 0;
        $cb = static function () use (&$called): void {
            $called++;
        };

        self::assertTrue($trigger->poll($cb));
        self::assertTrue($trigger->isFired());
        self::assertSame(1, $called);
        self::assertFileDoesNotExist($this->flag);

        // 再写一次也不会触发（已 fired）
        file_put_contents($this->flag, '1');
        self::assertFalse($trigger->poll($cb));
        self::assertSame(1, $called);
    }

    public function testEmptyPathIsNoop(): void
    {
        $trigger = new DrainTrigger('');

        self::assertFalse($trigger->poll(static function (): void {
        }));
    }
}
