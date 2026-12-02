<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Relay;

use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Redis\RedisSubscriber;
use TypePhpSkeleton\Server\Connection\ConnectionRegistry;

/**
 * WebSocket 跨副本中继（E 剩余项）：把 D5.1 在 SSE 上验证过的方案搬到 WS。
 *
 * 为什么 WS 不能直接复用 `SseRelay`：SSE 只按 group 投递，而 WS 的业务入口是
 * `sendToUid()`（某用户的所有端）和 `broadcast()`（全服），目标语义不同。
 * 但消息格式、origin 去重、坏包丢弃三条纪律完全一致，所以这里是对齐实现而非另起一套。
 *
 * 一次 `sendToUid()` 的路径：
 *   1. 本副本先直接下发（低延迟；Redis 挂了也不影响单副本可用性）；
 *   2. 再把 `{origin, type:'uid', value:'u1', message}` 发布到中继频道；
 *   3. 各副本订阅协程收到后跳过 origin 与自己相同的那条（本副本已直投），其余本地投递。
 *
 * 边界：中继只保证「最终送达各副本的本地连接」，不保证顺序与恰好一次
 * （与 SSE 一致：Redis pub/sub 是至多一次，丢了就是丢了，不补发）。
 */
final class WsRelay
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

    /** @return array{origin:string,type:string,value:string,message:string} */
    public static function format(string $type, string $value, string $message, string $origin): string
    {
        return (string) json_encode(
            ['origin' => $origin, 'type' => $type, 'value' => $value, 'message' => $message],
            JSON_UNESCAPED_UNICODE
        );
    }

    /** @return array{origin:string,type:string,value:string,message:string}|null 结构不对返回 null，调用方丢弃 */
    public static function parse(string $payload): ?array
    {
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return null;
        }
        $type = $decoded['type'] ?? null;
        $value = $decoded['value'] ?? '';
        $message = $decoded['message'] ?? null;
        $origin = $decoded['origin'] ?? '';

        if (!is_string($type) || !RelayTarget::isValid($type)) {
            return null;
        }
        if (!is_string($value) || !is_string($message) || !is_string($origin)) {
            return null;
        }
        // origin 必须非空：缺失就等于去重失效，自己的消息会被自己再投一遍
        if ($origin === '') {
            return null;
        }
        // uid / group 必须有目标名；all 是广播，value 允许为空串
        if ($type !== RelayTarget::ALL && $value === '') {
            return null;
        }

        return ['origin' => $origin, 'type' => $type, 'value' => $value, 'message' => $message];
    }

    /** 发到中继频道；Redis 不可用时返回 false，调用方只保留本副本投递 */
    public function publish(string $type, string $value, string $message): bool
    {
        try {
            Redis::publish($this->channel, self::format($type, $value, $message, $this->origin));

            return true;
        } catch (\Throwable $e) {
            echo 'ws relay: publish failed ' . $e->getMessage() . "\n";

            return false;
        }
    }

    /**
     * 收到一条中继消息：解析 → 跳过自己发的 → 按目标类型下发给本地连接。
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

        return match ($event['type']) {
            RelayTarget::UID => $registry->sendToUid($event['value'], $event['message']),
            RelayTarget::GROUP => $registry->sendToGroup($event['value'], $event['message']),
            RelayTarget::ALL => $registry->broadcast($event['message']),
            default => 0,
        };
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
                    echo 'ws relay: delivered=' . $delivered . "\n";
                }
            },
            null,
            static function (\Throwable $e): void {
                echo 'ws relay: subscribe error ' . $e->getMessage() . "\n";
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
