<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Connection;

use TypePhpSkeleton\Contracts\ConnectionInterface;

/**
 * 连接注册表：connectionId → 连接，外加 uid / group 两组索引。
 *
 * 三条纪律：
 *   1. 只在同一事件循环内使用（单进程内无锁；多副本时不做跨进程共享，要广播得走 Redis）；
 *   2. 索引与连接表必须同步维护，断连时由 `remove()` 一次性摘干净，避免僵尸 uid；
 *   3. `sendToUid()` 找不到人返回 0 而不是抛异常——业务上「对端已离线」是常态。
 */
final class ConnectionRegistry
{
    /** @var array<string, ConnectionInterface> */
    private array $connections = [];

    /** @var array<string, array<string, true>> uid => connectionId 集合 */
    private array $uidIndex = [];

    /** @var array<string, array<string, true>> group => connectionId 集合 */
    private array $groupIndex = [];

    /** @var array<string, string> connectionId => uid（反向索引，断连时 O(1) 摘除） */
    private array $connectionUid = [];

    /** @var array<string, array<string, true>> connectionId => group 集合 */
    private array $connectionGroups = [];

    public function add(ConnectionInterface $connection, ?string $uid = null): string
    {
        $id = $connection->id();
        // 同一 id 重复注册按覆盖处理，先摘旧索引，避免残留
        if (isset($this->connections[$id])) {
            $this->remove($id);
        }
        $this->connections[$id] = $connection;
        if ($uid !== null && $uid !== '') {
            $this->bindUid($id, $uid);
        }

        return $id;
    }

    /** 断连：连接表与两组索引一次摘干净 */
    public function remove(string $id): void
    {
        unset($this->connections[$id]);

        $uid = $this->connectionUid[$id] ?? null;
        if ($uid !== null) {
            unset($this->uidIndex[$uid][$id]);
            if ($this->uidIndex[$uid] === []) {
                unset($this->uidIndex[$uid]);
            }
            unset($this->connectionUid[$id]);
        }

        $groups = $this->connectionGroups[$id] ?? [];
        foreach ($groups as $group => $_) {
            unset($this->groupIndex[$group][$id]);
            if ($this->groupIndex[$group] === []) {
                unset($this->groupIndex[$group]);
            }
        }
        unset($this->connectionGroups[$id]);
    }

    public function get(string $id): ?ConnectionInterface
    {
        return $this->connections[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->connections[$id]);
    }

    public function count(): int
    {
        return count($this->connections);
    }

    /** @return list<string> 当前全部连接 ID（心跳巡检用） */
    public function ids(): array
    {
        return array_keys($this->connections);
    }

    public function bindUid(string $id, string $uid): bool
    {
        if ($uid === '' || !isset($this->connections[$id])) {
            return false;
        }
        // 一个连接只能绑一个 uid；换绑先摘旧索引
        $old = $this->connectionUid[$id] ?? null;
        if ($old !== null && $old !== $uid) {
            unset($this->uidIndex[$old][$id]);
            if ($this->uidIndex[$old] === []) {
                unset($this->uidIndex[$old]);
            }
        }
        $this->uidIndex[$uid][$id] = true;
        $this->connectionUid[$id] = $uid;

        return true;
    }

    public function unbindUid(string $id): void
    {
        $uid = $this->connectionUid[$id] ?? null;
        if ($uid === null) {
            return;
        }
        unset($this->uidIndex[$uid][$id]);
        if ($this->uidIndex[$uid] === []) {
            unset($this->uidIndex[$uid]);
        }
        unset($this->connectionUid[$id]);
    }

    public function uidOf(string $id): ?string
    {
        return $this->connectionUid[$id] ?? null;
    }

    public function bindGroup(string $group, string $id): bool
    {
        if ($group === '' || !isset($this->connections[$id])) {
            return false;
        }
        $this->groupIndex[$group][$id] = true;
        $this->connectionGroups[$id][$group] = true;

        return true;
    }

    public function unbindGroup(string $group, string $id): void
    {
        unset($this->groupIndex[$group][$id]);
        if (isset($this->groupIndex[$group]) && $this->groupIndex[$group] === []) {
            unset($this->groupIndex[$group]);
        }
        unset($this->connectionGroups[$id][$group]);
        if (isset($this->connectionGroups[$id]) && $this->connectionGroups[$id] === []) {
            unset($this->connectionGroups[$id]);
        }
    }

    /** @return list<string> */
    public function idsOfUid(string $uid): array
    {
        return array_keys($this->uidIndex[$uid] ?? []);
    }

    /** @return list<string> */
    public function idsOfGroup(string $group): array
    {
        return array_keys($this->groupIndex[$group] ?? []);
    }

    /** @return list<string> */
    public function groupsOf(string $id): array
    {
        return array_keys($this->connectionGroups[$id] ?? []);
    }

    public function sendToId(string $id, string $data): bool
    {
        $connection = $this->get($id);
        if ($connection === null) {
            return false;
        }

        return $this->safeSend($connection, $data);
    }

    /** 发给某 uid 的所有连接；返回成功条数，离线返回 0 */
    public function sendToUid(string $uid, string $data): int
    {
        return $this->sendMany($this->idsOfUid($uid), $data);
    }

    public function sendToGroup(string $group, string $data): int
    {
        return $this->sendMany($this->idsOfGroup($group), $data);
    }

    public function broadcast(string $data): int
    {
        $sent = 0;
        foreach ($this->connections as $connection) {
            if ($this->safeSend($connection, $data)) {
                $sent++;
            }
        }

        return $sent;
    }

    /** 关闭并摘除一条连接 */
    public function close(string $id): void
    {
        $connection = $this->get($id);
        if ($connection === null) {
            return;
        }
        try {
            $connection->close();
        } catch (\Throwable) {
            // 关闭失败不影响摘除，连接已经不可用
        }
        $this->remove($id);
    }

    /** 停机时统一关闭长连接（否则 shutdown 会被这些连接拖住）；返回关闭条数 */
    public function closeAll(): int
    {
        $ids = array_keys($this->connections);
        foreach ($ids as $id) {
            $this->close($id);
        }

        return count($ids);
    }

    /** @param list<string> $ids */
    private function sendMany(array $ids, string $data): int
    {
        $sent = 0;
        foreach ($ids as $id) {
            $connection = $this->connections[$id] ?? null;
            if ($connection !== null && $this->safeSend($connection, $data)) {
                $sent++;
            }
        }

        return $sent;
    }

    /** 单条发送失败（对端已断）只算 0，不让一个坏连接打断整轮广播 */
    private function safeSend(ConnectionInterface $connection, string $data): bool
    {
        try {
            return $connection->send($data);
        } catch (\Throwable) {
            return false;
        }
    }
}
