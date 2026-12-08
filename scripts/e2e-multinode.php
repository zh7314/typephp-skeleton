<?php

declare(strict_types=1);

/**
 * 多 gateway 节点联调（临时）：
 * u1 连 gw1、u2 连 gw2，验证 app → Redis pub/sub → 目标节点 → 客户端 的跨节点推送。
 */

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;

function httpJson(string $host, int $port, string $path, string $body): ?array
{
    $cli = new Client($host, $port);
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
    $resp = httpJson('tp-app', 9501, '/api/socket/ticket', json_encode(['uid' => $uid]));
    $t = is_array($resp) && is_array($resp['data'] ?? null) ? ($resp['data']['ticket'] ?? null) : null;

    return is_string($t) ? $t : null;
}

function wsConnect(string $host): ?Client
{
    $ws = new Client($host, 9503);
    $ws->set(['timeout' => 5.0]);
    if (!$ws->upgrade('/socket')) {
        echo "WS upgrade FAIL {$host}\n";

        return null;
    }

    return $ws;
}

function wsSend(Client $ws, string $cmd, string $reqId, array $data = []): void
{
    $ws->push(json_encode(['cmd' => $cmd, 'req_id' => $reqId, 'data' => $data], JSON_UNESCAPED_UNICODE));
}

function wsWait(Client $ws, string $cmd, float $timeout = 5.0): ?array
{
    $key = spl_object_id($ws);
    $pending = $GLOBALS['mnPending'][$key] ?? [];
    $kept = [];
    foreach ($pending as $frame) {
        if (($frame['cmd'] ?? '') === $cmd) {
            $GLOBALS['mnPending'][$key] = $kept;

            return $frame;
        }
        $kept[] = $frame;
    }
    $GLOBALS['mnPending'][$key] = $kept;

    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $ret = $ws->recv(max(0.2, $deadline - microtime(true)));
        if (!is_object($ret) || !isset($ret->data) || !is_string($ret->data) || $ret->data === '') {
            continue;
        }
        $frame = json_decode($ret->data, true);
        if (!is_array($frame)) {
            continue;
        }
        $got = is_string($frame['cmd'] ?? null) ? $frame['cmd'] : '';
        if ($got === 'ping') {
            continue;
        }
        if ($got === $cmd) {
            return $frame;
        }
        $GLOBALS['mnPending'][$key][] = $frame;
    }

    return null;
}

function ok(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException('ASSERT FAIL: ' . $msg);
    }
    echo 'PASS ' . $msg . "\n";
}

Coroutine\run(static function (): void {
    $GLOBALS['mnPending'] = [];
    Coroutine::sleep(1.0);

    $t1 = ticket('mn-u1');
    $t2 = ticket('mn-u2');
    ok(is_string($t1) && $t1 !== '', 'mn-u1 取到票据');
    ok(is_string($t2) && $t2 !== '', 'mn-u2 取到票据');

    $ws1 = wsConnect('tp-gw1');
    $ws2 = wsConnect('tp-gw2');
    ok($ws1 instanceof Client, 'mn-u1 连到 gw1');
    ok($ws2 instanceof Client, 'mn-u2 连到 gw2');

    wsSend($ws1, 'auth.login', 'a1', ['ticket' => $t1]);
    $a1 = wsWait($ws1, 'auth.login');
    ok(is_array($a1) && ($a1['code'] ?? -1) === 0, 'gw1 鉴权成功');
    $node1 = is_array($a1) ? ($a1['data']['node'] ?? '') : '';
    ok(is_string($node1) && str_starts_with($node1, 'gw1'), 'gw1 节点 ID 正确: ' . $node1);

    wsSend($ws2, 'auth.login', 'a2', ['ticket' => $t2]);
    $a2 = wsWait($ws2, 'auth.login');
    ok(is_array($a2) && ($a2['code'] ?? -1) === 0, 'gw2 鉴权成功');
    $node2 = is_array($a2) ? ($a2['data']['node'] ?? '') : '';
    ok(is_string($node2) && str_starts_with($node2, 'gw2'), 'gw2 节点 ID 正确: ' . $node2);

    // 跨节点：gw1 上的 u1 发给 gw2 上的 u2
    wsSend($ws1, 'msg.send', 'm1', ['to' => 'mn-u2', 'text' => 'cross-node']);
    $sent = wsWait($ws1, 'msg.send');
    ok(is_array($sent) && ($sent['data']['delivered'] ?? 0) >= 1, '跨节点 msg.send 命中目标节点');
    $got = wsWait($ws2, 'msg.new');
    ok(is_array($got) && ($got['data']['text'] ?? '') === 'cross-node', 'gw2 上的 u2 收到跨节点消息');

    // 跨节点会话广播
    $conv = 'mn-conv';
    wsSend($ws1, 'conv.subscribe', 's1', ['conversation' => $conv]);
    wsSend($ws2, 'conv.subscribe', 's2', ['conversation' => $conv]);
    ok((wsWait($ws1, 'conv.subscribe')['data']['subscribed'] ?? false) === true, 'u1 订阅会话');
    ok((wsWait($ws2, 'conv.subscribe')['data']['subscribed'] ?? false) === true, 'u2 订阅会话');

    wsSend($ws1, 'msg.send', 'c1', ['conversation' => $conv, 'text' => 'cross-conv']);
    $sent2 = wsWait($ws1, 'msg.send');
    ok(is_array($sent2) && ($sent2['data']['delivered'] ?? 0) >= 2, '会话广播命中两个节点');
    $c1 = wsWait($ws1, 'msg.new');
    $c2 = wsWait($ws2, 'msg.new');
    ok(is_array($c1) && ($c1['data']['text'] ?? '') === 'cross-conv', 'gw1 上的 u1 收到会话广播');
    ok(is_array($c2) && ($c2['data']['text'] ?? '') === 'cross-conv', 'gw2 上的 u2 收到会话广播');

    $ws1->close();
    $ws2->close();
    echo "MULTI-NODE PASS\n";
});
