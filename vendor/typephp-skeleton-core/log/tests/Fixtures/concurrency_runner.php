<?php

declare(strict_types=1);

/**
 * 并发写日志的独立执行器（脱离 PHPUnit 运行）。
 *
 * 为什么要单独起进程：PHPUnit 11 的错误处理器依赖「调用栈上有 TestCase 对象」，
 * 而协程切栈后这个前提不成立——只要协程里触发一条 E_WARNING，PHPUnit 就会抛
 * `NoTestCaseObjectOnCallStackException`，整轮测试直接中断（实测发生于 log 套件）。
 * 产品代码本身没问题（同一脚本独立跑 2000/2000 行），所以把压测放到子进程，
 * 父进程只断言输出。
 *
 * 输出一行：`lines=<实际> expected=<期望>`，退出码 0 表示跑完。
 */

require dirname(__DIR__, 5) . '/vendor/autoload.php';

use TypePhpSkeleton\Log\FileHandler;
use TypePhpSkeleton\Log\Level;
use TypePhpSkeleton\Log\Logger;

$workers = (int) ($argv[1] ?? 100);
$perWorker = (int) ($argv[2] ?? 20);

$dir = sys_get_temp_dir() . '/typephp-log-conc-' . bin2hex(random_bytes(4));
$handler = new FileHandler($dir, 'conc', '.log', Level::DEBUG, null, 4096);
$logger = new Logger('conc', [$handler]);

\Swoole\Coroutine\run(static function () use ($logger, $workers, $perWorker): void {
    for ($i = 0; $i < $workers; $i++) {
        \Swoole\Coroutine::create(static function () use ($logger, $i, $perWorker): void {
            for ($j = 0; $j < $perWorker; $j++) {
                $logger->info('worker={w} seq={s}', ['w' => $i, 's' => $j, 'pad' => str_repeat('p', 64)]);
                // Swoole 定时最小 1ms，低于它会发 E_WARNING
                \Swoole\Coroutine::sleep(0.001);
            }
        });
    }
});

$handler->flush();
$handler->close();

$content = (string) file_get_contents($handler->pathFor(date('Y-m-d')));
$lines = explode("\n", rtrim($content, "\n"));

$broken = 0;
foreach ($lines as $line) {
    if (preg_match('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] conc\.INFO: worker=\d+ seq=\d+ \{"w":\d+,"s":\d+,"pad":"p{64}"\}$/', $line) !== 1) {
        $broken++;
    }
}

echo 'lines=' . count($lines) . ' expected=' . ($workers * $perWorker) . ' broken=' . $broken . PHP_EOL;

foreach (glob($dir . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($dir);

exit($broken === 0 && count($lines) === $workers * $perWorker ? 0 : 1);
