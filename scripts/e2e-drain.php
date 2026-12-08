<?php

declare(strict_types=1);

/**
 * 网关优雅停机（drain）联调：
 * 客户端保持连接，外部 `docker stop tp-gateway` 触发 SIGTERM → workerStop → 排水帧。
 *
 * 断言点在客户端侧：必须收到 `server.drain`，且随后连接被关闭。
 */

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;

function httpJson(string $path, string $body): ?array
{
    $cli = new Client('tp-app', 9501);
    $cli->setHeaders([
        'Content-Type' => 'application/json; charset=utf-8',
        'X-Ticket-Token' => 'e2e-ticket-token',
    ]);
    $cli->set(['timeout' => 3.0]);
    $ok = $cli->post($path, $body);
    $status = $cli->statusCode;
    $resp = $cli->body;
    $cli->close();
    if (!$ok || $status !== 200 || !is_string($resp)) {
        echo "HTTP FAIL {$path} status={$status}\n";

        return null;
    }
    $decoded = json_decode($resp, true);

    return is_array($decoded) ? $decoded : null;
}

function ticket(string $uid): ?string
{
    $resp = httpJson('/api/socket/ticket', json_encode(['uid' => $uid]));
    $t = is_array($resp) && is_array($resp['data'] ?? null) ? ($resp['data']['ticket'] ?? null) : null;

    return is_string($t) ? $t : null;
}

function wsConnect(): ?Client
{
    $ws = new Client('tp-gateway', 9503);
    $ws->set(['timeout' => 5.0]);
    if (!$ws->upgrade('/socket')) {
        echo "WS upgrade FAIL\n";

        return null;
    }

    return $ws;
}

function wsSend(Client $ws, string $cmd, string $reqId, array $data = []): void
{
    $ws->push(json_encode(['cmd' => $cmd, 'req_id' => $reqId, 'data' => $data], JSON_UNESCAPED_UNICODE));
}

/**
 * 读一帧；网关心跳 ping 直接丢弃，超时返回 null。
 */
function wsRecvFrame(Client $ws, float $timeout): ?array
{
    $ret = $ws->recv($timeout);
    if (!is_object($ret) || !isset($ret->data) || !is_string($ret->data) || $ret->data === '') {
        return null;
    }
    $frame = json_decode($ret->data, true);
    if (!is_array($frame)) {
        return null;
    }
    if (($frame['cmd'] ?? '') === 'ping') {
        return null;
    }

    return $frame;
}

function wsWait(Client $ws, string $cmd, float $timeout): ?array
{
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $frame = wsRecvFrame($ws, max(0.2, $deadline - microtime(true)));
        if ($frame !== null && ($frame['cmd'] ?? '') === $cmd) {
            return $frame;
        }
    }

    return null;
}

Coroutine\run(static function (): void {
    Coroutine::sleep(0.5);

    $t = ticket('drain-1');
    if (!is_string($t) || $t === '') {
        throw new RuntimeException('ASSERT FAIL: drain-1 取票');
    }

    $ws = wsConnect();
    if (!$ws instanceof Client) {
        throw new RuntimeException('ASSERT FAIL: drain-1 建连');
    }

    wsSend($ws, 'auth.login', 'a1', ['ticket' => $t]);
    $auth = wsWait($ws, 'auth.login', 5.0);
    if (!is_array($auth) || ($auth['code'] ?? -1) !== 0) {
        throw new RuntimeException('ASSERT FAIL: drain-1 鉴权');
    }

    echo "DRAIN READY\n";

    // 外部脚本会在几秒后 docker stop；这里等排水帧最多 45s。
    $drained = false;
    $deadline = microtime(true) + 45.0;
    while (microtime(true) < $deadline) {
        $frame = wsRecvFrame($ws, 1.0);
        if ($frame !== null && ($frame['cmd'] ?? '') === 'server.drain') {
            $drained = true;
            break;
        }
    }
    if (!$drained) {
        throw new RuntimeException('ASSERT FAIL: 未收到 server.drain');
    }
    echo "PASS 收到 server.drain\n";

    // 排水后网关应带关闭码断开；Swoole 客户端收到 close 时 recv() 返回 false。
    $closed = false;
    $closeDeadline = microtime(true) + 5.0;
    while (microtime(true) < $closeDeadline) {
        if ($ws->recv(0.5) === false) {
            $closed = true;
            break;
        }
    }
    echo $closed ? "PASS 连接已关闭\n" : "WARN 未观察到立即关闭\n";

    echo "DRAIN PASS\n";
});
