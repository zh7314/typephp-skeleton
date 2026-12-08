<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\RedisSubscriber;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;

/**
 * 推送消费者：每个 gateway worker 订阅自己的 `socket:push:{node}` 频道，
 * 收到 `{uid, frame}` 后用本地连接表投递。
 *
 * 订阅必须独占连接（`RedisSubscriber` 内部自行建立），因此这里起一个常驻协程。
 */
final class PushConsumer
{
    private ?RedisSubscriber $subscriber = null;

    public function __construct(
        private readonly string $nodeId,
        private readonly ConnectionRegistry $registry,
        private readonly ?GatewayMetrics $metrics = null,
    ) {
    }

    /**
     * 在当前进程起订阅协程（非阻塞）。
     */
    public function start(): void
    {
        $consumer = $this;

        \Swoole\Coroutine::create(static function () use ($consumer): void {
            $consumer->listen();
        });
    }

    /**
     * 阻塞式订阅循环：断线由 `RedisSubscriber` 自动重连，直到 `stop()`。
     */
    public function listen(): void
    {
        $this->subscriber = new RedisSubscriber(
            (string) Repository::get('redis.host', '127.0.0.1'),
            (int) Repository::get('redis.port', 6379),
            (string) Repository::get('redis.password', ''),
            (int) Repository::get('redis.database', 0),
        );

        $this->subscriber->subscribe(
            [$this->channelName()],
            function (string $channel, string $payload): void {
                $this->accept($payload);
            },
            null,
            static function (\Throwable $e): void {
                echo 'gateway: push subscribe error ' . $e->getMessage() . "\n";
            },
        );
    }

    /**
     * @return int 本地实际投递的连接数
     */
    public function accept(string $payload): int
    {
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return 0;
        }

        $uid = $decoded['uid'] ?? null;
        $frame = $decoded['frame'] ?? null;
        if (!is_string($uid) || $uid === '' || !is_array($frame)) {
            return 0;
        }

        $encoded = json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return 0;
        }

        $delivered = $this->registry->sendToUid($uid, $encoded);
        $this->metrics?->pushed($delivered);

        return $delivered;
    }

    public function stop(): void
    {
        $this->subscriber?->stop();
    }

    /** `Redis::publish()` 加了 `redis.key_prefix`，订阅端必须用完整频道名 */
    private function channelName(): string
    {
        $prefix = (string) Repository::get('redis.key_prefix', '');
        $channel = SocketKeys::pushChannel($this->nodeId);

        return $prefix === '' ? $channel : $prefix . $channel;
    }
}
