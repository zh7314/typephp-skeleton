<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Push;

use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;

/**
 * 推送客户端（app worker 侧使用）。
 *
 * 链路：app 查在线状态 → 按 gateway 节点 PUBLISH `socket:push:{node}` →
 * 该节点的 `PushConsumer` 用本地 `ConnectionRegistry` 投递。
 *
 * 在线状态是 Redis SET（uid → 节点集合），gateway 连接建立时加入、最后一个连接断开时移除；
 * 因此同一用户多端登录、跨节点连接都能被覆盖。
 */
final class PushClient
{
    public function __construct(private readonly OfflineQueue $offlineQueue)
    {
    }

    public static function fromConfig(): PushClient
    {
        return new PushClient(OfflineQueue::fromConfig());
    }

    /**
     * 推给单个用户；返回「命中的 gateway 节点数」，离线且允许排队时入离线队列。
     *
     * @param array<string, mixed> $message 完整帧（`cmd` + `data`）
     */
    public function toUid(string $uid, array $message, bool $queueIfOffline = true): int
    {
        if ($uid === '') {
            return 0;
        }

        $nodes = $this->liveNodes($uid);
        if ($nodes === []) {
            if ($queueIfOffline) {
                $this->offlineQueue->push($uid, $message);
            }

            return 0;
        }

        $encoded = $this->envelope($uid, $message);
        $delivered = 0;
        foreach ($nodes as $node) {
            Redis::publish(SocketKeys::pushChannel($node), $encoded);
            $delivered++;
        }

        return $delivered;
    }

    /**
     * @param array<int, string> $uids
     * @param array<string, mixed> $message
     */
    public function toUids(array $uids, array $message, bool $queueIfOffline = true): int
    {
        $delivered = 0;
        foreach ($uids as $uid) {
            $delivered += $this->toUid($uid, $message, $queueIfOffline);
        }

        return $delivered;
    }

    /**
     * 推给会话所有成员（成员集合由业务写入 `socket:conv:{id}`）。
     *
     * @param array<string, mixed> $message
     */
    public function toConversation(string $conversationId, array $message, bool $queueIfOffline = true): int
    {
        if ($conversationId === '') {
            return 0;
        }

        $uids = Redis::sMembers(SocketKeys::conversation($conversationId));

        return $this->toUids($uids, $message, $queueIfOffline);
    }

    public function online(string $uid): bool
    {
        return $uid !== '' && $this->liveNodes($uid) !== [];
    }

    /**
     * 在线节点（顺手剔除已死节点）。
     *
     * presence 是「uid → 节点集合」，SET 上的 TTL 会被任一存活节点续期，
     * 死节点不会自己过期。用节点注册键做存活确认，避免消息发到没有订阅者的频道后
     * 既不投递、也不进离线队列。
     *
     * @return list<string>
     */
    private function liveNodes(string $uid): array
    {
        $nodes = Redis::sMembers(SocketKeys::presence($uid));
        $live = [];
        foreach ($nodes as $node) {
            if ($node === '') {
                continue;
            }
            if (!Redis::exists(SocketKeys::node($node))) {
                Redis::sRem(SocketKeys::presence($uid), [$node]);
                continue;
            }
            $live[] = $node;
        }

        return $live;
    }

    /**
     * 推送信封：`uid` 决定投给该节点上哪些连接，`frame` 是原样下发的协议帧。
     *
     * @param array<string, mixed> $message
     */
    private function envelope(string $uid, array $message): string
    {
        $json = json_encode(
            ['uid' => $uid, 'frame' => $message],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        return is_string($json) ? $json : '{"uid":"","frame":{}}';
    }
}
