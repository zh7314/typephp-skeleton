<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Support\SelfCheck;

/**
 * 自检项的 PHPUnit 形态（A9 起）：一条用例对应 `support/SelfCheck::run()` 里的一个检查项。
 *
 * 与 `php tests/run.php` 共用同一份断言逻辑——改一处两边同时变，不会出现「脚本绿、单测红」的分叉。
 */
final class SelfCheckTest extends TestCase
{
    /** @var array<int, array{name: string, ok: bool, detail: string}>|null */
    private static ?array $cases = null;

    /** @return array<int, array{name: string, ok: bool, detail: string}> */
    private static function cases(): array
    {
        return self::$cases ??= SelfCheck::run();
    }

    /** @return iterable<string, array{0: string}> */
    public static function caseNames(): iterable
    {
        foreach (self::cases() as $case) {
            yield $case['name'] => [$case['name']];
        }
    }

    #[DataProvider('caseNames')]
    public function testSelfCheckCase(string $name): void
    {
        foreach (self::cases() as $case) {
            if ($case['name'] === $name) {
                self::assertTrue($case['ok'], $name . ($case['detail'] !== '' ? ' (' . $case['detail'] . ')' : ''));

                return;
            }
        }

        self::fail('selfcheck case missing: ' . $name);
    }

    public function testAtLeastNineCases(): void
    {
        self::assertGreaterThanOrEqual(9, count(self::cases()));
    }
}
