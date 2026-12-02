<?php

declare(strict_types=1);

/**
 * WS 冒烟客户端（D2 验收）：握手 → 收 welcome → ping/pong → whoami → 回声 → 关闭。
 *
 * 跑法（compose 网络内）：
 *   docker run --rm --network typephp-skeleton_default -v "${PWD}:/app" -w /app \
 *     phpswoole/swoole:php8.4-alpine php scripts/ws-client.php --host=app --port=8080 --path=/ws --uid=42
 */

$options = getopt('', ['host::', 'port::', 'path::', 'uid::']);
$host = (string) ($options['host'] ?? '127.0.0.1');
$port = (int) ($options['port'] ?? 8080);
$path = (string) ($options['path'] ?? '/ws');
$uid = (string) ($options['uid'] ?? '');

$url = $path . ($uid === '' ? '' : '?uid=' . rawurlencode($uid));
$fail = 0;

\Swoole\Coroutine\run(static function () use ($host, $port, $url, &$fail): void {
    $client = new \Swoole\Coroutine\Http\Client($host, $port);
    $client->set(['timeout' => 5]);

    if (!$client->upgrade($url)) {
        echo "FAIL upgrade status={$client->statusCode} err={$client->errCode}\n";
        $fail = 1;

        return;
    }
    echo "OK upgrade\n";

    $welcome = $client->recv(3);
    if ($welcome === false) {
        echo "FAIL welcome recv timeout\n";
        $fail = 1;

        return;
    }
    echo 'welcome: ' . (string) $welcome->data . "\n";

    $client->push('ping');
    $pong = $client->recv(3);
    if ($pong === false || (string) $pong->data !== 'pong') {
        echo 'FAIL ping -> ' . ($pong === false ? 'timeout' : (string) $pong->data) . "\n";
        $fail = 1;
    } else {
        echo "OK ping -> pong\n";
    }

    $client->push('whoami');
    $who = $client->recv(3);
    echo 'whoami: ' . ($who === false ? 'timeout' : (string) $who->data) . "\n";

    $client->push('你好 WS');
    $echo = $client->recv(3);
    $expected = 'echo:你好 WS';
    if ($echo === false || (string) $echo->data !== $expected) {
        echo 'FAIL echo -> ' . ($echo === false ? 'timeout' : (string) $echo->data) . "\n";
        $fail = 1;
    } else {
        echo "OK echo:你好 WS\n";
    }

    $client->close();
    echo "OK close\n";
});

exit($fail);

