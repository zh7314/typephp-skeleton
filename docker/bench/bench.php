<?php

declare(strict_types=1);

/**
 * 协程压测器（Swoole 协程客户端，keep-alive 复用连接）。
 *
 * 用法：
 *   php bench.php <url> <并发数> <持续秒数> [预热秒数]
 *
 * 例：
 *   php bench.php http://app:8080/api/test/random 100 15
 *
 * 输出：请求总数、RPS、延迟分位（p50/p90/p99/max）、非 200 计数、失败计数。
 * 说明：压测端与被测端都在同一 docker 网络内，走容器内网，不经宿主机端口映射。
 */
if ($argc < 4) {
    fwrite(STDERR, "usage: php bench.php <url> <concurrency> <seconds> [warmup]\n");
    exit(2);
}

$url = (string) $argv[1];
$concurrency = max(1, (int) $argv[2]);
$seconds = max(1, (int) $argv[3]);
$warmup = max(0, (int) ($argv[4] ?? 3));

$parts = parse_url($url);
if ($parts === false || !isset($parts['host'])) {
    fwrite(STDERR, "invalid url: {$url}\n");
    exit(2);
}
$host = (string) $parts['host'];
$port = (int) ($parts['port'] ?? 80);
$path = (string) ($parts['path'] ?? '/');
if (isset($parts['query'])) {
    $path .= '?' . $parts['query'];
}

/** 每个协程独立统计，结束后汇总（避免共享写入抖动） */
$results = [];
$bins = [];          // 延迟直方图：0.1ms 一档，上限 5s
for ($i = 0; $i <= 100000; $i++) {
    $bins[$i] = 0;
}
$binTotal = 0;
$nonOk = 0;
$failed = 0;

\Swoole\Runtime::enableCoroutine();

\Co\run(static function () use (
    $host,
    $port,
    $path,
    $concurrency,
    $seconds,
    $warmup,
    &$results,
    &$bins,
    &$binTotal,
    &$nonOk,
    &$failed
): void {
    $deadline = microtime(true) + $warmup + $seconds;
    $startAt = microtime(true) + $warmup;

    for ($i = 0; $i < $concurrency; $i++) {
        \Swoole\Coroutine::create(static function () use (
            $host,
            $port,
            $path,
            $deadline,
            $startAt,
            &$bins,
            &$binTotal,
            &$nonOk,
            &$failed,
            &$started
        ): void {
            $client = new \Swoole\Coroutine\Http\Client($host, $port);
            $client->set([
                'keep_alive' => true,
                'timeout' => 5.0,
                'http_compression' => false,
            ]);

            while (true) {
                $now = microtime(true);
                if ($now >= $deadline) {
                    break;
                }
                if ($now < $startAt) {
                    \Swoole\Coroutine::sleep(0.01);
                    continue;
                }

                $t0 = hrtime(true);
                $ok = $client->get($path);
                $costMs = (hrtime(true) - $t0) / 1e6;

                if (!$ok) {
                    $failed++;
                } else {
                    if ($client->statusCode !== 200) {
                        $nonOk++;
                    }
                    $bin = (int) round($costMs * 50);
                    if ($bin < 0) {
                        $bin = 0;
                    }
                    if ($bin > 100000) {
                        $bin = 50000;
                    }
                    $bins[$bin] = ($bins[$bin] ?? 0) + 1;
                    $binTotal++;
                }
            }
            $client->close();
        });
    }
});

$elapsed = (float) $seconds;
$total = $binTotal;
$rps = $elapsed > 0 ? $total / $elapsed : 0.0;

/** 从直方图取分位（返回毫秒） */
$quantile = static function (float $q) use ($bins, $binTotal): float {
    if ($binTotal === 0) {
        return 0.0;
    }
    $target = (int) ceil($binTotal * $q);
    $acc = 0;
    foreach ($bins as $bin => $count) {
        $acc += $count;
        if ($acc >= $target) {
            return $bin / 50.0;
        }
    }
    return 0.0;
};

$maxBin = 0;
foreach ($bins as $bin => $count) {
    if ($count > 0) {
        $maxBin = $bin;
    }
}

printf(
    "{\"url\":\"%s\",\"concurrency\":%d,\"seconds\":%d,\"total\":%d,\"rps\":%.1f,"
    . "\"p50_ms\":%.2f,\"p90_ms\":%.2f,\"p99_ms\":%.2f,\"max_ms\":%.2f,"
    . "\"non_200\":%d,\"failed\":%d}\n",
    $path,
    $concurrency,
    $seconds,
    $total,
    $rps,
    $quantile(0.50),
    $quantile(0.90),
    $quantile(0.99),
    $maxBin / 50.0,
    $nonOk,
    $failed
);
