<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Support\AotCompat;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Kernel\App;

/**
 * AOT 兼容探针的「Zend 侧」断言。
 *
 * 边界要说清楚：这里全绿只代表语义在 Zend 上成立，**不能替代**二进制里的那一跑。
 * 真正防回归的是 `GET /doctor?aot=1`（同一份 `AotCompat::run()` 编进 .bin 后执行）。
 * 本文件守两件事：
 * 1. 探针本身没有写错（期望值写错会变成假绿灯）；
 * 2. 每一项都被明确分级（必要 / 非必要），不允许出现「没标签的用例」。
 */
final class AotCompatTest extends TestCase
{
    public function testAllChecksPassOnZend(): void
    {
        $cases = AotCompat::run();
        $failing = [];
        foreach ($cases as $case) {
            if (!$case['ok']) {
                $failing[] = $case['name'] . ' -> 期望 ' . $case['expect'] . '，实际 ' . $case['actual'];
            }
        }

        self::assertSame([], $failing, "以下检查在 Zend 上就不成立：\n" . implode("\n", $failing));
    }

    public function testEveryCheckIsClassified(): void
    {
        foreach (AotCompat::run() as $case) {
            self::assertContains(
                $case['level'],
                [AotCompat::LEVEL_REQUIRED, AotCompat::LEVEL_INFO],
                '检查项必须显式分级：' . $case['name']
            );
            self::assertNotSame('', $case['why'], '检查项必须写清为什么需要它：' . $case['name']);
            self::assertNotSame('', $case['expect'], '检查项必须写清期望值：' . $case['name']);
        }
    }

    public function testRequiredChecksKeepCoverage(): void
    {
        $summary = AotCompat::summarize(AotCompat::run());

        // 低于这个数量说明有人删了必要项；只允许往上加，不允许悄悄减。
        self::assertGreaterThanOrEqual(10, $summary['required'], '必要检查少于 10 项，疑似被删减');
        self::assertSame(0, $summary['required_failed']);
        self::assertTrue($summary['ok']);
        self::assertSame($summary['total'], $summary['required'] + 4, '非必要快照项应固定为 4 项');
    }

    public function testRouteExposesProbe(): void
    {
        // 探针挂在 /doctor?aot=1 上：健康检查默认要便宜，探针只在门禁里按需跑
        $response = App::create()->handle(new Request('GET', '/doctor', ['aot' => '1']));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('"aot":{"ok":true', $response->body);
        self::assertStringContainsString('"required_failed":0', $response->body);
    }
}
