<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Log\FileHandler;
use TypePhpSkeleton\Log\Logger;
use TypePhpSkeleton\Log\Record;

/**
 * 并发写日志：100 协程 × 20 行，断言文件里恰好 2000 行且每行都完整（无交错断行）。
 *
 * 需要 Swoole 扩展；本机开发用的 PHP CLI 没有 swoole，因此无扩展时 skip 并在 AOT 镜像里跑。
 */
final class ConcurrencyTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('需要 Swoole 扩展（在 AOT 镜像或带 swoole 的 CLI 里跑）');
        }
        $this->dir = sys_get_temp_dir() . '/typephp-log-conc-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testConcurrentWritesProduceNoInterleavedLines(): void
    {
        $handler = new FileHandler($this->dir, 'conc', '.log', \TypePhpSkeleton\Log\Level::DEBUG, null, 4096);
        $logger = new Logger('conc', [$handler]);

        $workers = 100;
        $perWorker = 20;
        for ($i = 0; $i < $workers; $i++) {
            \Swoole\Coroutine::create(static function () use ($logger, $i, $perWorker): void {
                for ($j = 0; $j < $perWorker; $j++) {
                    $logger->info('worker={w} seq={s}', ['w' => $i, 's' => $j, 'pad' => str_repeat('p', 64)]);
                    \Swoole\Coroutine::sleep(0.0005);
                }
            });
        }
        // 等所有协程写完
        while (true) {
            $exists = \Swoole\Coroutine::stats();
            if (($exists['coroutine_num'] ?? 0) === 0) {
                break;
            }
            \Swoole\Coroutine::sleep(0.01);
        }
        $handler->flush();

        $path = $handler->pathFor(date('Y-m-d'));
        $content = (string) file_get_contents($path);
        $lines = explode("\n", rtrim($content, "\n"));

        self::assertCount($workers * $perWorker, $lines);
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression(
                '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] conc\.INFO: worker=\d+ seq=\d+ \{"w":\d+,"s":\d+,"pad":"p{64}"\}$/',
                $line
            );
        }
        $handler->close();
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
