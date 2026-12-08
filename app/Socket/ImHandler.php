<?php

declare(strict_types=1);

namespace App\Socket;

use App\Service\MessageId;
use App\Service\MessageRepository;
use TypePhpSkeleton\Push\OfflineQueue;
use TypePhpSkeleton\Push\PushClient;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Sensitive\SensitiveFilter;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;

/**
 * IM 最小业务命令实现（demo）。
 *
 * 演示「网关 → app → 落库 → 推送回网关」的闭环：
 * - `msg.send`  雪flake ID + 敏感词过滤 + MySQL 落库 + 在线推送/离线队列；
 * - `msg.pull`  按会话增量拉历史（同时推进已读位点），未带会话时退化为离线队列；
 * - `msg.read`  更新已读回执并广播 `msg.read`；
 * - `msg.receipts` 查询会话内所有人的已读位点。
 *
 * 不做好友关系、群管理、消息撤回等产品语义；真实项目替换本类即可，网关无需改动。
 */
final class ImHandler
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function echo(string $uid, array $data, array $context): array
    {
        return ['data' => $data];
    }

    /**
     * 发消息：`to` 定向给个人，`conversation` 广播给会话成员（至少给一个）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function send(string $uid, array $data, array $context): array
    {
        $to = is_string($data['to'] ?? null) ? trim($data['to']) : '';
        $conversation = is_string($data['conversation'] ?? null) ? trim($data['conversation']) : '';
        $text = is_string($data['text'] ?? null) ? $data['text'] : '';
        $clientMsgId = is_string($data['client_msg_id'] ?? null) ? trim($data['client_msg_id']) : '';
        $clientMsgId = substr($clientMsgId, 0, 64);

        if ($to === '' && $conversation === '') {
            return ['code' => 40001, 'msg' => 'to or conversation required'];
        }
        if ($text === '') {
            return ['code' => 40001, 'msg' => 'text required'];
        }

        $conversationId = $conversation !== '' ? $conversation : self::directConversation($uid, $to);
        if ($conversationId === '') {
            return ['code' => 40001, 'msg' => 'invalid conversation'];
        }

        $text = SensitiveFilter::fromConfig()->replace($text);
        $id = MessageId::next();
        $at = time();

        $repository = new MessageRepository();
        $persistedId = $repository->append($id, $conversationId, $uid, $to, $text, $clientMsgId);

        if ($conversation === '') {
            // 单聊：把双方加进会话成员，后续按会话拉历史/广播都能命中
            Redis::sAdd(SocketKeys::conversation($conversationId), array_values(array_unique([$uid, $to])));
        } else {
            Redis::sAdd(SocketKeys::conversation($conversationId), [$uid]);
        }

        // 唯一索引命中：客户端重试，返回原消息，不重复推送。
        if ($persistedId !== $id) {
            $existing = $repository->findById($persistedId);
            $existingConversation = $conversationId;
            $existingAt = $at;
            if ($existing !== null) {
                $existingConversation = $existing['conversation'];
                $existingAt = $existing['at'];
            }

            return ['data' => [
                'id' => $persistedId,
                'conversation' => $existingConversation,
                'client_msg_id' => $clientMsgId,
                'duplicate' => true,
                'delivered' => 0,
                'at' => $existingAt,
            ]];
        }

        $frame = [
            'cmd' => 'msg.new',
            'req_id' => '',
            'code' => 0,
            'data' => [
                'id' => $id,
                'conversation' => $conversationId,
                'from' => $uid,
                'to' => $to,
                'client_msg_id' => $clientMsgId,
                'text' => $text,
                'at' => $at,
            ],
            'msg' => '',
        ];

        $push = PushClient::fromConfig();
        $delivered = $to !== ''
            ? $push->toUid($to, $frame)
            : $push->toConversation($conversationId, $frame);

        return ['data' => [
            'id' => $id,
            'conversation' => $conversationId,
            'client_msg_id' => $clientMsgId,
            'duplicate' => false,
            'delivered' => $delivered,
            'at' => $at,
        ]];
    }

    /**
     * 拉取消息：带 `conversation` 时按 `after_id` 增量读 MySQL，并推进已读位点；
     * 不带时保持旧行为，从离线队列取。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function pull(string $uid, array $data, array $context): array
    {
        $limit = is_int($data['limit'] ?? null) ? (int) $data['limit'] : 20;
        $limit = max(1, min(200, $limit));
        $conversation = is_string($data['conversation'] ?? null) ? trim($data['conversation']) : '';

        if ($conversation !== '') {
            $afterId = is_int($data['after_id'] ?? null) ? (int) $data['after_id'] : 0;
            $repository = new MessageRepository();
            $messages = $repository->history($conversation, $afterId, $limit);
            if ($messages !== []) {
                $last = $messages[count($messages) - 1];
                $repository->markRead($conversation, $uid, $last['id']);
            }

            return ['data' => [
                'conversation' => $conversation,
                'messages' => $messages,
                'count' => count($messages),
            ]];
        }

        $messages = OfflineQueue::fromConfig()->pop($uid, $limit);

        return ['data' => ['messages' => $messages, 'count' => count($messages)]];
    }

    /**
     * 标记已读：推进自己的位点，并向会话广播 `msg.read`。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function read(string $uid, array $data, array $context): array
    {
        $conversation = is_string($data['conversation'] ?? null) ? trim($data['conversation']) : '';
        $lastMessageId = is_int($data['last_message_id'] ?? null) ? (int) $data['last_message_id'] : 0;

        if ($conversation === '' || $lastMessageId <= 0) {
            return ['code' => 40001, 'msg' => 'conversation and last_message_id required'];
        }

        $repository = new MessageRepository();
        $repository->markRead($conversation, $uid, $lastMessageId);

        $frame = [
            'cmd' => 'msg.read',
            'req_id' => '',
            'code' => 0,
            'data' => [
                'conversation' => $conversation,
                'uid' => $uid,
                'last_message_id' => $lastMessageId,
                'at' => time(),
            ],
            'msg' => '',
        ];
        PushClient::fromConfig()->toConversation($conversation, $frame);

        return ['data' => [
            'conversation' => $conversation,
            'last_message_id' => $lastMessageId,
            'receipts' => $repository->receipts($conversation),
        ]];
    }

    /**
     * 查询会话已读回执。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function receipts(string $uid, array $data, array $context): array
    {
        $conversation = is_string($data['conversation'] ?? null) ? trim($data['conversation']) : '';
        if ($conversation === '') {
            return ['code' => 40001, 'msg' => 'conversation required'];
        }

        return ['data' => [
            'conversation' => $conversation,
            'receipts' => (new MessageRepository())->receipts($conversation),
        ]];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function subscribe(string $uid, array $data, array $context): array
    {
        $conversation = is_string($data['conversation'] ?? null) ? trim($data['conversation']) : '';
        if ($conversation === '') {
            return ['code' => 40001, 'msg' => 'conversation required'];
        }
        Redis::sAdd(SocketKeys::conversation($conversation), [$uid]);

        return ['data' => ['conversation' => $conversation, 'subscribed' => true]];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function unsubscribe(string $uid, array $data, array $context): array
    {
        $conversation = is_string($data['conversation'] ?? null) ? trim($data['conversation']) : '';
        if ($conversation === '') {
            return ['code' => 40001, 'msg' => 'conversation required'];
        }
        Redis::sRem(SocketKeys::conversation($conversation), [$uid]);

        return ['data' => ['conversation' => $conversation, 'subscribed' => false]];
    }

    /**
     * 单聊会话 ID：两端 uid 排序后拼接，双方算出的值一致。
     */
    public static function directConversation(string $a, string $b): string
    {
        if ($a === '' || $b === '') {
            return '';
        }

        return $a < $b ? 'dm:' . $a . ':' . $b : 'dm:' . $b . ':' . $a;
    }
}
