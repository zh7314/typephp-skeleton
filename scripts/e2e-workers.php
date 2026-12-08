<?php

declare(strict_types=1);

/**
 * 单 gateway 多 worker 联调：
 * 同一 gateway 进程 worker_num=2，验证连接被分到不同 worker、nodeId 独立、
 * 跨 worker 定向推送与会话广播都通过 Redis pub/sub 正确投递。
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

function wsWait(Client $ws, string $cmd, float $timeout = 5.0): ?array
{
    $key = spl_object_id($ws);
    $pending = $GLOBALS['wkPending'][$key] ?? [];
    $kept = [];
    foreach ($pending as $frame) {
        if (($frame['cmd'] ?? '') === $cmd) {
            $GLOBALS['wkPending'][$key] = $kept;

            return $frame;
        }
        $kept[] = $frame;
    }
    $GLOBALS['wkPending'][$key] = $kept;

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
        $GLOBALS['wkPending'][$key][] = $frame;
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
    $GLOBALS['wkPending'] = [];
    Coroutine::sleep(1.0);

    // 连续建连，直到两个 worker 的 nodeId 都出现（Swoole master 负责分发）
    $clients = [];
    $byNode = [];
    for ($i = 1; $i <= 30; $i++) {
        $uid = 'wk-' . $i;
        $t = ticket($uid);
        if (!is_string($t) || $t === '') {
            throw new RuntimeException('ASSERT FAIL: ' . $uid . ' 取票');
        }
        $ws = wsConnect();
        if (!$ws instanceof Client) {
            throw new RuntimeException('ASSERT FAIL: ' . $uid . ' 建连');
        }
        wsSend($ws, 'auth.login', 'a' . $i, ['ticket' => $t]);
        $auth = wsWait($ws, 'auth.login');
        if (!is_array($auth) || ($auth['code'] ?? -1) !== 0) {
            throw new RuntimeException('ASSERT FAIL: ' . $uid . ' 鉴权');
        }
        $node = (string) ($auth['data']['node'] ?? '');
        $clients[$uid] = $ws;
        $byNode[$node][] = $uid;
        if (count($byNode) >= 2) {
            break;
        }
        // 给 master 的分发表一点更新窗口，避免连续建连被整批压到同一个 worker。
        Coroutine::sleep(0.2);
    }

    $nodeSummary = [];
    foreach ($byNode as $nodeName => $members) {
        $nodeSummary[] = $nodeName . '(' . count($members) . ')';
    }
    ok(count($byNode) >= 2, '连接分布到两个 worker: ' . implode(', ', $nodeSummary));
    $nodes = array_keys($byNode);
    sort($nodes);
    ok(str_ends_with($nodes[0], '#0') && str_ends_with($nodes[1], '#1'), 'worker nodeId 独立: ' . implode(', ', $nodes));

    $node0 = $nodes[0];
    $node1 = $nodes[1];
    $senderUid = $byNode[$node0][0];
    $targetUid = $byNode[$node1][0];
    $sender = $clients[$senderUid];
    $target = $clients[$targetUid];
    ok($sender instanceof Client && $target instanceof Client, '取到跨 worker 的两端: ' . $senderUid . ' / ' . $targetUid);

    // 跨 worker 定向推送
    wsSend($sender, 'msg.send', 'm1', ['to' => $targetUid, 'text' => 'cross-worker']);
    $sent = wsWait($sender, 'msg.send');
    ok(is_array($sent) && ($sent['data']['delivered'] ?? 0) >= 1, '跨 worker msg.send 命中目标节点');
    $got = wsWait($target, 'msg.new');
    ok(is_array($got) && ($got['data']['text'] ?? '') === 'cross-worker', '目标 worker 上的用户收到消息');

    // 跨 worker 会话广播
    $conv = 'wk-conv';
    wsSend($sender, 'conv.subscribe', 's1', ['conversation' => $conv]);
    wsSend($target, 'conv.subscribe', 's2', ['conversation' => $conv]);
    ok((wsWait($sender, 'conv.subscribe')['data']['subscribed'] ?? false) === true, '发送端订阅会话');
    ok((wsWait($target, 'conv.subscribe')['data']['subscribed'] ?? false) === true, '接收端订阅会话');

    wsSend($sender, 'msg.send', 'c1', ['conversation' => $conv, 'text' => 'cross-worker-conv']);
    $sent2 = wsWait($sender, 'msg.send');
    ok(is_array($sent2) && ($sent2['data']['delivered'] ?? 0) >= 2, '会话广播命中两个 worker');
    $c1 = wsWait($sender, 'msg.new');
    $c2 = wsWait($target, 'msg.new');
    ok(is_array($c1) && ($c1['data']['text'] ?? '') === 'cross-worker-conv', '发送端收到会话广播');
    ok(is_array($c2) && ($c2['data']['text'] ?? '') === 'cross-worker-conv', '接收端收到会话广播');

    foreach ($clients as $ws) {
        $ws->close();
    }
    echo "WORKERS PASS\n";
});
