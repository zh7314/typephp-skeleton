<?php

declare(strict_types=1);

/**
 * TCP 冒烟客户端（D3）。
 *
 * 用法（容器内，与 app 同网络）：
 *   docker run --rm --network typephp-skeleton_default -v "${PWD}:/app" -w /app \
 *     phpswoole/swoole:php8.4-alpine php scripts/tcp-client.php --host=app --port=9502
 *
 * 发 ping / hello / quit 三帧，打印回包；`--protocol=length_prefix` 可测另一种拆帧。
 */

$options = getopt('', ['host::', 'port::', 'protocol::']);
$host = (string) ($options['host'] ?? '127.0.0.1');
$port = (int) ($options['port'] ?? 9502);
$protocol = (string) ($options['protocol'] ?? 'line');

$client = new Swoole\Coroutine\Client(SWOOLE_SOCK_TCP);

Swoole\Coroutine\run(static function () use ($client, $host, $port, $protocol): void {
$client->set(['timeout' => 2.0]);
if (!$client->connect($host, $port, 2.0)) {
    fwrite(STDERR, "connect failed: {$host}:{$port} errCode={$client->errCode}\n");
    exit(1);
}

$encode = static function (string $payload) use ($protocol): string {
    return $protocol === 'length_prefix' ? pack('N', strlen($payload)) . $payload : $payload . "\n";
};

$buffer = '';
$readFrame = static function () use ($client, $protocol, &$buffer): ?string {
    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline) {
        if ($protocol === 'length_prefix') {
            if (strlen($buffer) >= 4) {
                $length = (int) (unpack('N', substr($buffer, 0, 4))[1] ?? 0);
                if (strlen($buffer) >= 4 + $length) {
                    $frame = substr($buffer, 4, $length);
                    $buffer = substr($buffer, 4 + $length);

                    return $frame;
                }
            }
        } elseif (($pos = strpos($buffer, "\n")) !== false) {
            $frame = rtrim(substr($buffer, 0, $pos), "\r");
            $buffer = substr($buffer, $pos + 1);

            return $frame;
        }

        $chunk = $client->recv(1.0);
        if ($chunk === false) {
            return null;
        }
        $buffer .= (string) $chunk;
    }

    return null;
};

foreach (['ping', 'hello', 'quit'] as $message) {
    $client->send($encode($message));
    $reply = $readFrame();
    printf("%-6s -> %s\n", $message, $reply ?? '(no reply)');
}

$client->close();
});
