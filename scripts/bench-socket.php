<?php

declare(strict_types=1);

/**
 * socket 网关压测：N 条常驻 WS 连接，各自串行发 `echo` 并计时。
 *
 * 只压「握手 + 鉴权 + 网关限流 + 内部 HTTP 回调」这条链路，不碰 MySQL：
 * 目的是拿到网关自身的吞吐/尾延迟基线，业务写入压测请另写脚本。
 *
 * 环境变量（由 e2e.ps1 -Mode bench 注入）：
 *   BENCH_CONNECTIONS  并发连接数，默认 100
 *   BENCH_DURATION     压测时长（秒），默认 5
 *   E2E_APP_HOST / E2E_APP_PORT / E2E_GATEWAY_HOST / E2E_GATEWAY_PORT
 */

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Http\Client;

function benchTicket(string $uid): ?string
{
    $host = getenv('E2E_APP_HOST') ?: 'tp-app';
    $port = (int) (getenv('E2E_APP_PORT') ?: 9501);

    $cli = new Client($host, $port);
    $cli->setHeaders([
        'Content-Type' => 'application/json; charset=utf-8',
        'X-Ticket-Token' => getenv('E2E_TICKET_ISSUE_TOKEN') ?: 'e2e-ticket-token',
    ]);
    $cli->set(['timeout' => 5.0]);
    $ok = $cli->post('/api/socket/ticket', json_encode(['uid' => $uid]));
    $status = $cli->statusCode;
    $body = $cli->body;
    $cli->close();

    if (!$ok || $status !== 200 || !is_string($body)) {
        return null;
    }
    $decoded = json_decode($body, true);
    $ticket = is_array($decoded) && is_array($decoded['data'] ?? null) ? ($decoded['data']['ticket'] ?? null) : null;

    return is_string($ticket) ? $ticket : null;
}

/**
 * @param list<float> $sorted 已升序
 */
function benchPercentile(array $sorted, float $percent): float
{
    $count = count($sorted);
    if ($count === 0) {
        return 0.0;
    }
    $index = (int) ceil($percent / 100.0 * $count) - 1;
    $index = max(0, min($count - 1, $index));

    return $sorted[$index];
}

Coroutine\run(static function (): void {
    $connections = max(1, (int) (getenv('BENCH_CONNECTIONS') ?: 100));
    $duration = max(1.0, (float) (getenv('BENCH_DURATION') ?: 5));
    $gatewayHost = getenv('E2E_GATEWAY_HOST') ?: 'tp-gateway';
    $gatewayPort = (int) (getenv('E2E_GATEWAY_PORT') ?: 9503);

    // 预留 2s 给建连 + 鉴权，所有连接在这个时刻同时开始压。
    $startAt = microtime(true) + 2.0;
    $endAt = $startAt + $duration;
    $results = new Channel($connections);

    for ($i = 0; $i < $connections; $i++) {
        $index = $i;
        Coroutine::create(static function () use ($index, $results, $startAt, $endAt, $gatewayHost, $gatewayPort): void {
            $latencies = [];
            $errors = 0;

            $uid = 'bench-' . $index;
            $ticket = benchTicket($uid);
            if ($ticket === null) {
                $results->push(['latencies' => [], 'errors' => 1, 'reason' => 'ticket']);

                return;
            }

            $ws = new Client($gatewayHost, $gatewayPort);
            $ws->set(['timeout' => 5.0]);
            if (!$ws->upgrade('/socket')) {
                $results->push(['latencies' => [], 'errors' => 1, 'reason' => 'upgrade']);

                return;
            }

            $ws->push(json_encode([
                'cmd' => 'auth.login',
                'req_id' => 'auth-' . $index,
                'data' => ['ticket' => $ticket],
            ], JSON_UNESCAPED_UNICODE));

            $authed = false;
            $authDeadline = microtime(true) + 5.0;
            while (microtime(true) < $authDeadline) {
                $ret = $ws->recv(1.0);
                if (!is_object($ret) || !isset($ret->data) || !is_string($ret->data)) {
                    continue;
                }
                $frame = json_decode($ret->data, true);
                if (is_array($frame) && ($frame['cmd'] ?? '') === 'auth.login' && ($frame['code'] ?? -1) === 0) {
                    $authed = true;
                    break;
                }
            }
            if (!$authed) {
                $results->push(['latencies' => [], 'errors' => 1, 'reason' => 'auth']);

                return;
            }

            // 对齐统一起跑时刻
            $wait = $startAt - microtime(true);
            if ($wait > 0) {
                Coroutine::sleep($wait);
            }

            $seq = 0;
            while (microtime(true) < $endAt) {
                $seq++;
                $reqId = 'b' . $index . '-' . $seq;
                $t0 = microtime(true);
                $ws->push(json_encode([
                    'cmd' => 'echo',
                    'req_id' => $reqId,
                    'data' => ['i' => $seq],
                ], JSON_UNESCAPED_UNICODE));

                $ok = false;
                $recvDeadline = $t0 + 5.0;
                while (microtime(true) < $recvDeadline) {
                    $ret = $ws->recv(max(0.1, $recvDeadline - microtime(true)));
                    if (!is_object($ret) || !isset($ret->data) || !is_string($ret->data) || $ret->data === '') {
                        continue;
                    }
                    $frame = json_decode($ret->data, true);
                    if (!is_array($frame)) {
                        continue;
                    }
                    $cmd = (string) ($frame['cmd'] ?? '');
                    if ($cmd === 'ping' || $cmd === 'pong') {
                        continue;
                    }
                    if (($frame['req_id'] ?? '') === $reqId) {
                        $ok = ($frame['code'] ?? -1) === 0;
                        break;
                    }
                }

                if (!$ok) {
                    $errors++;
                    break;
                }
                $latencies[] = (microtime(true) - $t0) * 1000.0;
            }

            $ws->close();
            $results->push(['latencies' => $latencies, 'errors' => $errors, 'reason' => '']);
        });
    }

    $all = [];
    $errors = 0;
    $reasons = [];
    for ($i = 0; $i < $connections; $i++) {
        $row = $results->pop(30.0);
        if (!is_array($row)) {
            $errors++;
            $reasons['timeout'] = ($reasons['timeout'] ?? 0) + 1;
            continue;
        }
        foreach ($row['latencies'] as $value) {
            $all[] = (float) $value;
        }
        $errors += (int) $row['errors'];
        $reason = (string) $row['reason'];
        if ($reason !== '') {
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }
    }

    $total = count($all);
    if ($total === 0) {
        echo 'BENCH FAIL total=0 errors=' . $errors . ' reasons=' . json_encode($reasons) . "\n";
        exit(1);
    }

    sort($all);
    $sum = 0.0;
    foreach ($all as $value) {
        $sum += $value;
    }
    $qps = $total / $duration;

    echo 'BENCH connections=' . $connections
        . ' duration=' . number_format($duration, 2) . 's'
        . ' total=' . $total
        . ' errors=' . $errors
        . ' qps=' . number_format($qps, 1)
        . ' avg=' . number_format($sum / $total, 3) . 'ms'
        . ' p50=' . number_format(benchPercentile($all, 50), 3) . 'ms'
        . ' p95=' . number_format(benchPercentile($all, 95), 3) . 'ms'
        . ' p99=' . number_format(benchPercentile($all, 99), 3) . 'ms'
        . ' max=' . number_format($all[$total - 1], 3) . 'ms'
        . "\n";

    if ($errors > 0) {
        echo 'BENCH FAIL errors=' . $errors . ' reasons=' . json_encode($reasons) . "\n";
        exit(1);
    }

    echo "BENCH PASS\n";
});
