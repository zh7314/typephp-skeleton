<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Push;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;

/**
 * 离线消息队列（按 uid）。
 *
 * 只做最朴素的「进队 → 上线后拉取」：列表尾插、裁到上限、整队 TTL。
 * 不在这里做去重/已读/顺序修正——那些属于业务语义，放 app 层。
 */
final class OfflineQueue
{
    public function __construct(private readonly int $max, private readonly int $ttl)
    {
    }

    public static function fromConfig(): OfflineQueue
    {
        return new OfflineQueue(
            max(0, (int) Repository::get('socket.offline_queue_max', 100)),
            max(0, (int) Repository::get('socket.offline_queue_ttl', 604800)),
        );
    }

    /**
     * 入队；`max<=0` 表示关闭离线队列，直接丢弃。
     *
     * @param array<string, mixed> $payload
     */
    public function push(string $uid, array $payload): bool
    {
        if ($this->max <= 0 || $uid === '') {
            return false;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return false;
        }

        $key = SocketKeys::offline($uid);
        Redis::rPush($key, [$json]);
        Redis::lTrim($key, -$this->max, -1);
        if ($this->ttl > 0) {
            Redis::expire($key, $this->ttl);
        }

        return true;
    }

    /**
     * 出队最多 `$limit` 条（先进先出）；坏 JSON 直接跳过。
     *
     * @return list<array<string, mixed>>
     */
    public function pop(string $uid, int $limit = 20): array
    {
        if ($this->max <= 0 || $limit <= 0 || $uid === '') {
            return [];
        }

        $key = SocketKeys::offline($uid);
        $messages = [];
        for ($i = 0; $i < $limit; $i++) {
            $raw = Redis::lPop($key);
            if ($raw === null) {
                break;
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $messages[] = $decoded;
            }
        }

        return $messages;
    }

    public function count(string $uid): int
    {
        if ($this->max <= 0 || $uid === '') {
            return 0;
        }

        return Redis::lLen(SocketKeys::offline($uid));
    }
}
