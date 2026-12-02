<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Relay;

use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Redis\RedisSubscriber;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;

/**
 * SSE 跨副本中继（D5.1）：注册表是进程内的，推送想覆盖所有副本就得经 Redis pub/sub 转一圈。
 *
 * 一次广播的路径：
 *   1. 本副本先 `sendToGroup()`（低延迟、Redis 挂了也能用）；
 *   2. 再把 `{origin, group, message}` 发布到中继频道；
 *   3. 各副本的订阅协程收到后，**跳过 origin 与自己相同的那条**（本副本已经直投过），其余再分组下发。
 *
 * 消息格式用 JSON（不自定义分隔符）：换行、分隔符都不需要转义规则，坏包也能安全丢弃。
 */
final class SseRelay
{
    private ?RedisSubscriber $subscriber = null;

    public function __construct(
        private readonly string $channel,
        private readonly string $origin,
        ?RedisSubscriber $subscriber = null,
    ) {
        $this->subscriber = $subscriber;
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function origin(): string
    {
        return $this->origin;
    }

    /** @return array{origin:string,group:string,message:string} */
    public static function format(string $group, string $message, string $origin): string
    {
        return (string) json_encode(['origin' => $origin, 'group' => $group, 'message' => $message], JSON_UNESCAPED_UNICODE);
    }

    /** @return array{origin:string,group:string,message:string}|null 结构不对返回 null，由调用方丢弃 */
    public static function parse(string $payload): ?array
    {
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return null;
        }
        $group = $decoded['group'] ?? null;
        $message = $decoded['message'] ?? null;
        $origin = $decoded['origin'] ?? '';

        if (!is_string($group) || !is_string($message) || $group === '' || !is_string($origin)) {
            return null;
        }

        return ['origin' => $origin, 'group' => $group, 'message' => $message];
    }

    /** 发到中继频道；Redis 不可用时返回 false，调用方只保留本副本投递 */
    public function publish(string $group, string $message): bool
    {
        try {
            Redis::publish($this->channel, self::format($group, $message, $this->origin));

            return true;
        } catch (\Throwable $e) {
            echo 'sse relay: publish failed ' . $e->getMessage() . "\n";

            return false;
        }
    }

    /**
     * 收到一条中继消息：解析 → 跳过自己发的 → 下发给本地分组。
     *
     * @return int 实际投递到的本地连接数
     */
    public function accept(string $payload, ConnectionRegistry $registry): int
    {
        $event = self::parse($payload);
        if ($event === null) {
            return 0;
        }
        if ($event['origin'] === $this->origin) {
            return 0; // 本副本发布时已直投，避免重复
        }

        return $registry->sendToGroup($event['group'], $event['message']);
    }

    /** 在当前协程里跑订阅循环（断线自动重连），直到 `stop()` */
    public function listen(ConnectionRegistry $registry): void
    {
        $this->subscriber ??= new RedisSubscriber(
            (string) \TypePhpSkeleton\Config\Repository::get('redis.host', '127.0.0.1'),
            (int) \TypePhpSkeleton\Config\Repository::get('redis.port', 6379),
            (string) \TypePhpSkeleton\Config\Repository::get('redis.password', ''),
            (int) \TypePhpSkeleton\Config\Repository::get('redis.database', 0),
        );

        $this->subscriber->subscribe(
            [$this->channelName()],
            function (string $channel, string $payload) use ($registry): void {
                $delivered = $this->accept($payload, $registry);
                if ($delivered > 0) {
                    echo 'sse relay: delivered=' . $delivered . "\n";
                }
            },
            null,
            static function (\Throwable $e): void {
                echo 'sse relay: subscribe error ' . $e->getMessage() . "\n";
            },
        );
    }

    public function stop(): void
    {
        $this->subscriber?->stop();
    }

    /** `Redis::publish()` 会给频道名加 `redis.key_prefix`，订阅端必须用同一个完整名 */
    private function channelName(): string
    {
        $prefix = (string) \TypePhpSkeleton\Config\Repository::get('redis.key_prefix', '');

        return $prefix === '' ? $this->channel : $prefix . $this->channel;
    }
}
