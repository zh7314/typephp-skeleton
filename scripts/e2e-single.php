<?php

declare(strict_types=1);

/**
 * socket 栈端到端联调脚本（临时，不入库）。
 *
 * 运行在 compose 网络内，使用运行镜像自带的 Swoole 协程客户端：
 *   HTTP app:9501 取票 → WS gateway:9503 鉴权/命令/推送。
 */

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;

function httpJson(string $host, int $port, string $path, string $body, array $headers = []): ?array
{
    $cli = new Client($host, $port);
    $cli->setHeaders(array_merge([
        'Content-Type' => 'application/json; charset=utf-8',
        'X-Ticket-Token' => 'e2e-ticket-token',
    ], $headers));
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
    if (!is_array($decoded)) {
        echo "HTTP FAIL decode {$path}: {$resp}\n";
        return null;
    }

    return $decoded;
}

/**
 * 只关心状态码的 POST（发券鉴权负向用例）。
 */
function httpPostStatus(string $host, int $port, string $path, string $body, array $headers = []): int
{
    $cli = new Client($host, $port);
    $cli->setHeaders(array_merge(['Content-Type' => 'application/json; charset=utf-8'], $headers));
    $cli->set(['timeout' => 3.0]);
    $cli->post($path, $body);
    $status = (int) $cli->statusCode;
    $cli->close();

    return $status;
}

function ticket(string $uid): ?string
{
    $host = getenv('E2E_APP_HOST') ?: 'tp-app';
    $port = (int) (getenv('E2E_APP_PORT') ?: 9501);
    $resp = httpJson($host, $port, '/api/socket/ticket', json_encode(['uid' => $uid]));
    $t = is_array($resp) && is_array($resp['data'] ?? null) ? ($resp['data']['ticket'] ?? null) : null;

    return is_string($t) ? $t : null;
}

function httpGetJson(string $host, int $port, string $path, array $headers = []): ?array
{
    $cli = new Client($host, $port);
    if ($headers !== []) {
        $cli->setHeaders($headers);
    }
    $cli->set(['timeout' => 10.0]);
    $ok = $cli->get($path);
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

/**
 * 只关心状态码的 GET（内部接口鉴权负向用例）。
 */
function httpGetStatus(string $host, int $port, string $path, array $headers = []): int
{
    $cli = new Client($host, $port);
    if ($headers !== []) {
        $cli->setHeaders($headers);
    }
    $cli->set(['timeout' => 5.0]);
    $cli->get($path);
    $status = (int) $cli->statusCode;
    $cli->close();

    return $status;
}

function wsConnect(string $path): ?Client
{
    $host = getenv('E2E_GATEWAY_HOST') ?: 'tp-gateway';
    $port = (int) (getenv('E2E_GATEWAY_PORT') ?: 9503);
    $ws = new Client($host, $port);
    $ws->set(['timeout' => 5.0]);
    if (!$ws->upgrade($path)) {
        echo "WS upgrade FAIL {$path}\n";
        return null;
    }

    return $ws;
}

function wsSend(Client $ws, string $cmd, string $reqId, array $data = []): void
{
    $frame = ['cmd' => $cmd, 'req_id' => $reqId, 'data' => $data];
    $ws->push(json_encode($frame, JSON_UNESCAPED_UNICODE));
}

function wsRecv(Client $ws, float $timeout = 3.0): ?array
{
    $ret = $ws->recv($timeout);
    // Swoole 6 的 recv() 返回 Frame 或 false，没有 $client->data 属性
    if (!is_object($ret) || !isset($ret->data) || !is_string($ret->data) || $ret->data === '') {
        return null;
    }
    $decoded = json_decode($ret->data, true);

    return is_array($decoded) ? $decoded : null;
}

/**
 * 等到指定命令的帧；跳过网关心跳 ping，其它帧先缓存，后续 wsWait 还能取到。
 */
function wsWait(Client $ws, string $cmd, float $timeout = 3.0): ?array
{
    $key = spl_object_id($ws);
    $pending = $GLOBALS['wsPending'][$key] ?? [];
    $kept = [];
    foreach ($pending as $frame) {
        if (($frame['cmd'] ?? '') === $cmd) {
            $GLOBALS['wsPending'][$key] = $kept;

            return $frame;
        }
        $kept[] = $frame;
    }
    $GLOBALS['wsPending'][$key] = $kept;

    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $frame = wsRecv($ws, max(0.2, $deadline - microtime(true)));
        if ($frame === null) {
            continue;
        }
        $got = is_string($frame['cmd'] ?? null) ? $frame['cmd'] : '';
        if ($got === $cmd) {
            return $frame;
        }
        if ($got === 'ping') {
            continue;
        }
        $GLOBALS['wsPending'][$key][] = $frame;
    }

    return null;
}

function assertTrue(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('ASSERT FAIL: ' . $message);
    }
    echo 'PASS ' . $message . "\n";
}

Coroutine\run(static function (): void {
    $GLOBALS['wsPending'] = [];

    // 等 gateway 的 push 订阅协程就绪
    Coroutine::sleep(1.0);

    // 发券接口鉴权：配置了 socket.ticket_issue_token 后必须带 X-Ticket-Token
    $host = getenv('E2E_APP_HOST') ?: 'tp-app';
    $port = (int) (getenv('E2E_APP_PORT') ?: 9501);
    $uidBody = json_encode(['uid' => 'u-auth']);
    assertTrue(httpPostStatus($host, $port, '/api/socket/ticket', $uidBody) === 401, '发券缺令牌返回 401');
    assertTrue(
        httpPostStatus($host, $port, '/api/socket/ticket', $uidBody, ['X-Ticket-Token' => 'wrong']) === 403,
        '发券错令牌返回 403'
    );
    assertTrue(
        httpPostStatus($host, $port, '/api/socket/ticket', $uidBody, ['X-Ticket-Token' => 'e2e-ticket-token']) === 200,
        '发券正确令牌返回 200'
    );

    $t1 = ticket('u1');
    assertTrue(is_string($t1) && $t1 !== '', 'u1 取到票据');

    $ws1 = wsConnect('/socket');
    assertTrue($ws1 instanceof Client, 'u1 WS 建连');

    wsSend($ws1, 'auth.login', 'a1', ['ticket' => $t1]);
    $auth1 = wsWait($ws1, 'auth.login', 3.0);
    assertTrue(is_array($auth1) && ($auth1['code'] ?? -1) === 0, 'u1 票据鉴权成功');
    assertTrue(($auth1['data']['uid'] ?? '') === 'u1', 'u1 会话 uid 正确');

    wsSend($ws1, 'echo', 'e1', ['hi' => 'there']);
    $echo = wsWait($ws1, 'echo', 3.0);
    assertTrue(is_array($echo) && ($echo['data']['hi'] ?? '') === 'there', 'echo 原样返回');

    // u2 未连接：msg.send 应该走离线队列
    wsSend($ws1, 'msg.send', 'm1', ['to' => 'u2', 'text' => 'hello-u2']);
    $sent = wsWait($ws1, 'msg.send', 3.0);
    assertTrue(is_array($sent) && ($sent['code'] ?? -1) === 0, 'msg.send 返回成功');
    assertTrue(($sent['data']['delivered'] ?? -1) === 0, 'u2 离线时 delivered=0');

    $t2 = ticket('u2');
    assertTrue(is_string($t2) && $t2 !== '', 'u2 取到票据');
    $ws2 = wsConnect('/socket');
    assertTrue($ws2 instanceof Client, 'u2 WS 建连');
    wsSend($ws2, 'auth.login', 'a2', ['ticket' => $t2]);
    $auth2 = wsWait($ws2, 'auth.login', 3.0);
    assertTrue(is_array($auth2) && ($auth2['code'] ?? -1) === 0, 'u2 票据鉴权成功');

    wsSend($ws2, 'msg.pull', 'p2', ['limit' => 10]);
    $pulled = wsWait($ws2, 'msg.pull', 3.0);
    $messages = is_array($pulled) ? ($pulled['data']['messages'] ?? null) : null;
    assertTrue(is_array($messages) && count($messages) === 1, 'u2 拉到 1 条离线消息');
    assertTrue(($messages[0]['data']['text'] ?? '') === 'hello-u2', '离线消息内容正确');

    // u2 → u1 在线推送
    wsSend($ws2, 'msg.send', 'm2', ['to' => 'u1', 'text' => 'hi-u1']);
    $sent2 = wsWait($ws2, 'msg.send', 3.0);
    assertTrue(is_array($sent2) && ($sent2['data']['delivered'] ?? 0) >= 1, 'u2 推给在线 u1');
    $push = wsWait($ws1, 'msg.new', 3.0);
    assertTrue(is_array($push) && ($push['data']['text'] ?? '') === 'hi-u1', 'u1 收到 msg.new');

    // 会话订阅 + 广播
    $conv = 'c-e2e';
    wsSend($ws1, 'conv.subscribe', 's1', ['conversation' => $conv]);
    assertTrue((wsWait($ws1, 'conv.subscribe', 3.0)['data']['subscribed'] ?? false) === true, 'u1 订阅会话');
    wsSend($ws2, 'conv.subscribe', 's2', ['conversation' => $conv]);
    assertTrue((wsWait($ws2, 'conv.subscribe', 3.0)['data']['subscribed'] ?? false) === true, 'u2 订阅会话');

    wsSend($ws1, 'msg.send', 'c1', ['conversation' => $conv, 'text' => 'hello-conv']);
    $sent3 = wsWait($ws1, 'msg.send', 3.0);
    assertTrue(is_array($sent3) && ($sent3['data']['delivered'] ?? 0) >= 2, '会话消息命中两个节点连接');

    $conv1 = wsWait($ws1, 'msg.new', 3.0);
    $conv2 = wsWait($ws2, 'msg.new', 3.0);
    assertTrue(is_array($conv1) && ($conv1['data']['text'] ?? '') === 'hello-conv', 'u1 收到会话广播');
    assertTrue(is_array($conv2) && ($conv2['data']['text'] ?? '') === 'hello-conv', 'u2 收到会话广播');

    // 单连接限流：ping 不计，业务帧默认 60/10s，连发必然出现 42901
    for ($i = 0; $i < 80; $i++) {
        wsSend($ws1, 'echo', 'rl' . $i, ['i' => $i]);
    }
    $limited = false;
    $deadline = microtime(true) + 6.0;
    while (microtime(true) < $deadline) {
        $rateFrame = wsRecv($ws1, 0.5);
        if ($rateFrame !== null && (int) ($rateFrame['code'] ?? 0) === 42901) {
            $limited = true;
            break;
        }
    }
    assertTrue($limited, '单连接限流返回 42901');

    // 网关指标：内部令牌保护 + 各 worker 每 5s 落 Redis 的计数汇总
    $metricsToken = ['X-Internal-Token' => 'e2e-token'];
    assertTrue(
        httpGetStatus('tp-app', 9501, '/internal/socket/metrics') === 403,
        '指标接口无令牌返回 403'
    );

    $totals = null;
    $metricsDeadline = microtime(true) + 15.0;
    while (microtime(true) < $metricsDeadline) {
        $metricsBody = httpGetJson('tp-app', 9501, '/internal/socket/metrics', $metricsToken);
        $candidate = is_array($metricsBody) && is_array($metricsBody['data']['totals'] ?? null)
            ? $metricsBody['data']['totals']
            : null;
        if (is_array($candidate) && ($candidate['commands'] ?? 0) > 0 && ($candidate['rate_limited'] ?? 0) > 0) {
            $totals = $candidate;
            break;
        }
        Coroutine::sleep(1.0);
    }
    assertTrue(is_array($totals), '指标接口在 15s 内回收到计数');
    assertTrue(($totals['nodes'] ?? 0) >= 1, '指标至少包含 1 个节点');
    assertTrue(($totals['connections'] ?? 0) >= 2, '指标连接数 >= 2');
    assertTrue(($totals['pushes'] ?? 0) >= 1, '指标投递数 >= 1');
    assertTrue(($totals['errors'] ?? -1) === 0, '指标错误数为 0');

    // AOT 二进制里的语言级探针：/doctor 默认不跑，?aot=1 才执行
    $doctor = httpGetJson('tp-app', 9501, '/doctor?aot=1');
    $aot = is_array($doctor) && is_array($doctor['data']['aot'] ?? null) ? $doctor['data']['aot'] : null;
    assertTrue(
        is_array($aot) && ($aot['ok'] ?? false) === true && ($aot['required_failed'] ?? -1) === 0,
        'AOT 探针 required_failed=0（total=' . (is_array($aot) ? (string) ($aot['total'] ?? '?') : '?') . '）'
    );

    $ws1->close();
    $ws2->close();
    echo "ALL PASS\n";
});
