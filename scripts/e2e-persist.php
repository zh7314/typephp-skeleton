<?php

declare(strict_types=1);

/**
 * 持久化 + 已读回执 + 敏感词 + snowflake ID 联调（临时）。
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
    $cli->set(['timeout' => 5.0]);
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
    $ws = new Client('tp-gw1', 9503);
    $ws->set(['timeout' => 8.0]);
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
    $pending = $GLOBALS['pending'][$key] ?? [];
    $kept = [];
    foreach ($pending as $frame) {
        if (($frame['cmd'] ?? '') === $cmd) {
            $GLOBALS['pending'][$key] = $kept;
            return $frame;
        }
        $kept[] = $frame;
    }
    $GLOBALS['pending'][$key] = $kept;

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
        $GLOBALS['pending'][$key][] = $frame;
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
    $GLOBALS['pending'] = [];
    Coroutine::sleep(1.0);

    $t1 = ticket('p1');
    $t2 = ticket('p2');
    ok(is_string($t1) && $t1 !== '', 'p1 取票');
    ok(is_string($t2) && $t2 !== '', 'p2 取票');

    $ws1 = wsConnect();
    $ws2 = wsConnect();
    ok($ws1 instanceof Client && $ws2 instanceof Client, '两端建连');

    wsSend($ws1, 'auth.login', 'a1', ['ticket' => $t1]);
    wsSend($ws2, 'auth.login', 'a2', ['ticket' => $t2]);
    ok((wsWait($ws1, 'auth.login')['code'] ?? -1) === 0, 'p1 鉴权');
    ok((wsWait($ws2, 'auth.login')['code'] ?? -1) === 0, 'p2 鉴权');

    // 1) 落库 + 单聊cid + snowflake id
    wsSend($ws1, 'msg.send', 'm1', ['to' => 'p2', 'text' => 'hello-persist', 'client_msg_id' => 'c-1']);
    $sent1 = wsWait($ws1, 'msg.send');
    $id1 = is_array($sent1) ? (int) ($sent1['data']['id'] ?? 0) : 0;
    $cid = is_array($sent1) ? (string) ($sent1['data']['conversation'] ?? '') : '';
    ok($id1 > 0, 'msg.send 返回 snowflake id');
    ok(($sent1['data']['duplicate'] ?? null) === false, '首次发送不是重复');
    ok($cid === 'dm:p1:p2', '单聊会话 ID 规范: ' . $cid);

    $new1 = wsWait($ws2, 'msg.new');
    ok(is_array($new1) && (int) ($new1['data']['id'] ?? 0) === $id1, 'p2 收到同 ID 的 msg.new');

    // 2) 历史拉取 + 自动已读
    wsSend($ws2, 'msg.pull', 'p1', ['conversation' => $cid, 'after_id' => 0, 'limit' => 10]);
    $pulled = wsWait($ws2, 'msg.pull');
    $messages = is_array($pulled) ? ($pulled['data']['messages'] ?? []) : [];
    ok(is_array($messages) && count($messages) === 1, 'p2 拉到 1 条历史');
    ok((int) ($messages[0]['id'] ?? 0) === $id1 && ($messages[0]['text'] ?? '') === 'hello-persist', '历史内容正确');

    wsSend($ws1, 'msg.receipts', 'r1', ['conversation' => $cid]);
    $receipts = wsWait($ws1, 'msg.receipts');
    $p2Receipt = null;
    foreach (is_array($receipts) ? ($receipts['data']['receipts'] ?? []) : [] as $row) {
        if (($row['uid'] ?? '') === 'p2') {
            $p2Receipt = $row;
        }
    }
    ok(is_array($p2Receipt) && (int) $p2Receipt['last_message_id'] === $id1, 'p2 拉取后已读位点已落库');

    // 3) 敏感词过滤
    wsSend($ws1, 'msg.send', 'm2', ['to' => 'p2', 'text' => 'badword']);
    $sent2 = wsWait($ws1, 'msg.send');
    $id2 = is_array($sent2) ? (int) ($sent2['data']['id'] ?? 0) : 0;
    ok($id2 > $id1, '第二条消息 ID 单调递增');
    $new2 = wsWait($ws2, 'msg.new');
    ok(is_array($new2) && ($new2['data']['text'] ?? '') === '*******', 'push 内容已脱敏');

    wsSend($ws2, 'msg.pull', 'p2', ['conversation' => $cid, 'after_id' => $id1, 'limit' => 10]);
    $pulled2 = wsWait($ws2, 'msg.pull');
    $messages2 = is_array($pulled2) ? ($pulled2['data']['messages'] ?? []) : [];
    ok(is_array($messages2) && count($messages2) === 1 && ($messages2[0]['text'] ?? '') === '*******', '落库内容已脱敏');

    // 4) 显式已读 + 广播
    wsSend($ws2, 'msg.read', 'rd1', ['conversation' => $cid, 'last_message_id' => $id2]);
    $read = wsWait($ws2, 'msg.read');
    ok(is_array($read) && ($read['code'] ?? -1) === 0, 'msg.read 成功');
    $readPush = wsWait($ws1, 'msg.read');
    ok(is_array($readPush) && (int) ($readPush['data']['last_message_id'] ?? 0) === $id2, 'p1 收到已读广播');

    // 5) p1 全量拉取 + 回执
    wsSend($ws1, 'msg.pull', 'p1', ['conversation' => $cid, 'after_id' => 0, 'limit' => 10]);
    $all = wsWait($ws1, 'msg.pull');
    $allMessages = is_array($all) ? ($all['data']['messages'] ?? []) : [];
    ok(is_array($allMessages) && count($allMessages) === 2, 'p1 拉到 2 条历史');

    wsSend($ws1, 'msg.receipts', 'r2', ['conversation' => $cid]);
    $receipts2 = wsWait($ws1, 'msg.receipts');
    $rows = is_array($receipts2) ? ($receipts2['data']['receipts'] ?? []) : [];
    $byUid = [];
    foreach ($rows as $row) {
        $byUid[(string) ($row['uid'] ?? '')] = (int) ($row['last_message_id'] ?? 0);
    }
    ok(($byUid['p1'] ?? 0) === $id2 && ($byUid['p2'] ?? 0) === $id2, '双方回执位点都推进到最新');

    // 6) 客户端重试幂等：同一 client_msg_id 返回原 ID，且不新增消息
    wsSend($ws1, 'msg.send', 'm3', ['to' => 'p2', 'text' => 'hello-persist', 'client_msg_id' => 'c-1']);
    $dup = wsWait($ws1, 'msg.send');
    ok((int) ($dup['data']['id'] ?? 0) === $id1, '重复 client_msg_id 返回原 ID');
    ok(($dup['data']['duplicate'] ?? null) === true, '重复投递被标记 duplicate');

    wsSend($ws1, 'msg.pull', 'p3', ['conversation' => $cid, 'after_id' => 0, 'limit' => 10]);
    $afterDup = wsWait($ws1, 'msg.pull');
    ok(count(is_array($afterDup) ? ($afterDup['data']['messages'] ?? []) : []) === 2, '重复投递未新增消息');

    $ws1->close();
    $ws2->close();
    echo "PERSISTENCE PASS\n";
});
