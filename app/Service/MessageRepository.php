<?php

declare(strict_types=1);

namespace App\Service;

use TypePhpSkeleton\Database\DB;

/**
 * IM demo 的消息与已读回执仓储。
 *
 * 只做最基础的两张表：消息按 `(conversation_id, id)` 顺序读，已读回执按
 * `(conversation_id, uid)` 记录最后一条已读消息 ID。分页用 snowflake 的 `id > after_id`，
 * 天然避免 offset 越翻越慢。
 */
final class MessageRepository
{
    private const TABLE = 'typephp_test.im_messages';
    private const RECEIPTS = 'typephp_test.im_read_receipts';

    /**
     * 落库并返回真实 ID。
     *
     * `client_msg_id` 非空时先查后插，并用唯一索引兜住并发；命中重复时返回原 ID。
     * 主键由 snowflake 显式写入，因此这里用 `execute()` 而不是 `lastInsertId()`。
     */
    public function append(
        int $id,
        string $conversationId,
        string $fromUid,
        string $toUid,
        string $text,
        string $clientMsgId = '',
    ): int {
        if ($clientMsgId !== '') {
            $existing = $this->findByClientId($fromUid, $clientMsgId);
            if ($existing !== null) {
                return $existing['id'];
            }
        }

        try {
            DB::execute(
                'INSERT INTO ' . self::TABLE
                    . ' (id, conversation_id, from_uid, to_uid, client_msg_id, body, created_at)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $conversationId, $fromUid, $toUid, $clientMsgId, $text, time()],
            );
        } catch (\PDOException $e) {
            // 并发下另一个请求先插入：回查幂等键，返回它的 ID。
            if ($clientMsgId !== '' && (string) $e->getCode() === '23000') {
                $existing = $this->findByClientId($fromUid, $clientMsgId);
                if ($existing !== null) {
                    return $existing['id'];
                }
            }

            throw $e;
        }

        return $id;
    }

    /**
     * @return array{id: int, conversation: string, from: string, to: string, text: string, at: int}|null
     */
    public function findById(int $id): ?array
    {
        $rows = DB::select(
            'SELECT id, conversation_id, from_uid, to_uid, body, created_at FROM ' . self::TABLE . ' WHERE id = ? LIMIT 1',
            [$id],
        );

        return $rows === [] ? null : $this->hydrate($rows[0]);
    }

    /**
     * @return array{id: int, conversation: string, from: string, to: string, text: string, at: int}|null
     */
    public function findByClientId(string $fromUid, string $clientMsgId): ?array
    {
        if ($clientMsgId === '') {
            return null;
        }

        $rows = DB::select(
            'SELECT id, conversation_id, from_uid, to_uid, body, created_at FROM ' . self::TABLE
                . ' WHERE from_uid = ? AND client_key = ? LIMIT 1',
            [$fromUid, $clientMsgId],
        );

        return $rows === [] ? null : $this->hydrate($rows[0]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, conversation: string, from: string, to: string, text: string, at: int}
     */
    private function hydrate(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'conversation' => (string) ($row['conversation_id'] ?? ''),
            'from' => (string) ($row['from_uid'] ?? ''),
            'to' => (string) ($row['to_uid'] ?? ''),
            'text' => (string) ($row['body'] ?? ''),
            'at' => (int) ($row['created_at'] ?? 0),
        ];
    }

    /**
     * @return list<array{id: int, conversation: string, from: string, to: string, text: string, at: int}>
     */
    public function history(string $conversationId, int $afterId, int $limit): array
    {
        $limit = max(1, min(200, $limit));
        $rows = DB::select(
            'SELECT id, conversation_id, from_uid, to_uid, body, created_at FROM ' . self::TABLE
                . ' WHERE conversation_id = ? AND id > ? ORDER BY id ASC LIMIT ' . $limit,
            [$conversationId, $afterId],
        );

        $messages = [];
        foreach ($rows as $row) {
            $messages[] = [
                'id' => (int) ($row['id'] ?? 0),
                'conversation' => (string) ($row['conversation_id'] ?? ''),
                'from' => (string) ($row['from_uid'] ?? ''),
                'to' => (string) ($row['to_uid'] ?? ''),
                'text' => (string) ($row['body'] ?? ''),
                'at' => (int) ($row['created_at'] ?? 0),
            ];
        }

        return $messages;
    }

    public function markRead(string $conversationId, string $uid, int $lastMessageId): void
    {
        DB::execute(
            'INSERT INTO ' . self::RECEIPTS . ' (conversation_id, uid, last_message_id, updated_at) VALUES (?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE last_message_id = GREATEST(last_message_id, VALUES(last_message_id)), updated_at = VALUES(updated_at)',
            [$conversationId, $uid, $lastMessageId, time()],
        );
    }

    /**
     * @return list<array{uid: string, last_message_id: int, updated_at: int}>
     */
    public function receipts(string $conversationId): array
    {
        $rows = DB::select(
            'SELECT uid, last_message_id, updated_at FROM ' . self::RECEIPTS
                . ' WHERE conversation_id = ? ORDER BY uid ASC',
            [$conversationId],
        );

        $receipts = [];
        foreach ($rows as $row) {
            $receipts[] = [
                'uid' => (string) ($row['uid'] ?? ''),
                'last_message_id' => (int) ($row['last_message_id'] ?? 0),
                'updated_at' => (int) ($row['updated_at'] ?? 0),
            ];
        }

        return $receipts;
    }
}
