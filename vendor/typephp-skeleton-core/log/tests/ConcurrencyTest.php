<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Log\Record;

/**
 * 并发写日志：100 协程 × 20 行，断言每行都完整（无交错断行）。
 *
 * **为什么走子进程**：PHPUnit 11 的错误处理器要求调用栈上有 TestCase 对象，
 * 协程切栈后不成立；协程里只要冒一条警告就会抛 `NoTestCaseObjectOnCallStackException`
 * 把整轮测试打断。压测脚本放 `tests/fixtures/concurrency_runner.php` 独立跑，
 * 父进程只断言它输出的 `lines=2000 expected=2000 broken=0`。
 *
 * 需要 Swoole 扩展：本机 PHP CLI 没有，会 skip；在 AOT 镜像/带 swoole 的 CLI 里跑。
 */
final class ConcurrencyTest extends TestCase
{
    private const WORKERS = 100;

    private const PER_WORKER = 20;

    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('需要 Swoole 扩展（在 AOT 镜像或带 swoole 的 CLI 里跑）');
        }
    }

    public function testConcurrentWritesProduceNoInterleavedLines(): void
    {
        $runner = __DIR__ . '/Fixtures/concurrency_runner.php';
        self::assertFileExists($runner);

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner)
            . ' ' . self::WORKERS . ' ' . self::PER_WORKER . ' 2>&1';
        exec($command, $output, $exitCode);

        $text = implode("\n", $output);
        $expected = 'lines=' . (self::WORKERS * self::PER_WORKER) . ' expected=' . (self::WORKERS * self::PER_WORKER) . ' broken=0';

        self::assertSame(0, $exitCode, 'subprocess failed: ' . $text);
        self::assertStringContainsString($expected, $text);
    }

    public function testRecordCreationIsCheapEnoughForHotPath(): void
    {
        $start = hrtime(true);
        for ($i = 0; $i < 10000; $i++) {
            Record::make('app', 'info', 'x');
        }
        $ns = hrtime(true) - $start;
        self::assertLessThan(2000000000, $ns, '10000 条 Record 构造不应超过 2 秒');
    }
}
