<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Listener;

use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Server\Connection\SseConnection;

/**
 * SSE 监听器：同端口 `/events`，按 `?channel=` 订阅，复用 ConnectionRegistry 广播。
 *
 * 协议：`event: message` + `data: <一行>`，心跳是注释行 `: ping`（浏览器 EventSource 会忽略）。
 * 与 WS 一样，连接不参与 InFlight 计数；停机时 `closeAll()` 推关闭哨兵，loop 自行退出。
 */
final class SseListener
{
    public function __construct(
        private readonly string $path,
        private readonly ConnectionRegistry $registry,
        private readonly string $channelPrefix = 'sse:',
        private readonly float $heartbeatSeconds = 15.0,
        private readonly int $queueSize = 64,
    ) {
    }

    public function matches(\Swoole\Http\Request $request): bool
    {
        return $this->matchesPath(
            (string) ($request->server['request_uri'] ?? ''),
            (string) ($request->server['request_method'] ?? 'GET'),
        );
    }

    /** 纯字符串判断（单测用） */
    public function matchesPath(string $uri, string $method): bool
    {
        if (strtoupper($method) !== 'GET') {
            return false;
        }
        $queryAt = strpos($uri, '?');

        return ($queryAt === false ? $uri : substr($uri, 0, $queryAt)) === $this->path;
    }

    public function open(\Swoole\Http\Request $request, \Swoole\Http\Response $response): void
    {
        $channel = (string) ($request->get['channel'] ?? 'default');
        if ($channel === '') {
            $channel = 'default';
        }
        $uid = (string) ($request->get['uid'] ?? '');

        $response->header('Content-Type', 'text/event-stream; charset=utf-8');
        $response->header('Cache-Control', 'no-cache');
        $response->header('Connection', 'keep-alive');
        $response->header('X-Accel-Buffering', 'no');
        $response->status(200);
        $response->write(": connected\n\n");

        $connection = new SseConnection(bin2hex(random_bytes(8)), $this->queueSize);
        $this->registry->add($connection, $uid === '' ? null : $uid);
        $this->registry->bindGroup($this->group($channel), $connection->id());

        echo 'sse: open id=' . $connection->id() . ' channel=' . $channel
            . ' pid=' . getmypid() . ' total=' . $this->registry->count() . "\n";

        $heartbeat = $this->heartbeatSeconds;
        try {
            while (true) {
                $message = $connection->next($heartbeat);
                if ($message === null) {
                    break;
                }
                if ($message === '') {
                    // 心跳：注释行，EventSource 不派发事件，只用于保活与探测断连
                    $response->write(': ping ' . time() . "\n\n");
                    continue;
                }
                $response->write('event: message' . "\n" . 'data: ' . $this->sanitize($message) . "\n\n");
            }
        } catch (\Throwable $e) {
            echo 'sse: write failed id=' . $connection->id() . ' ' . $e->getMessage() . "\n";
        } finally {
            $this->registry->remove($connection->id());
            $connection->close();
            try {
                $response->close();
            } catch (\Throwable) {
                // 对端已断时 close 会抛，忽略
            }
            echo 'sse: close id=' . $connection->id() . ' total=' . $this->registry->count() . "\n";
        }
    }

    public function group(string $channel): string
    {
        return $this->channelPrefix . $channel;
    }

    /** SSE 的 data 不能含裸换行：一行消息拆成多行 data 不符合我们的简单协议，直接压成一行 */
    private function sanitize(string $message): string
    {
        return str_replace(["\r\n", "\r", "\n"], ' ', $message);
    }
}
