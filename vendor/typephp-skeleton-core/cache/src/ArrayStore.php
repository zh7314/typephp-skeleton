<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache;

/**
 * 进程内数组存储：单测、脚手架演示、以及「一次请求内多次读同一份配置」的场景。
 *
 * 生命周期与进程相同——常驻服务里它不会自己过期清理，只按需在读取时判断 TTL；
 * 因此不要把大量动态键塞进来（会一直占内存）。
 */
final class ArrayStore extends Store
{
    /** @var array<string, array{0: int, 1: string}> id => [过期时间戳(0=永久), 编码后的值] */
    private array $items = [];

    public function get(string $key, mixed $default = null): mixed
    {
        $id = $this->id($key);
        if (!array_key_exists($id, $this->items)) {
            return $default;
        }

        $entry = $this->items[$id];
        if ($this->isExpired($entry[0])) {
            unset($this->items[$id]);

            return $default;
        }

        return $this->unpack($entry[1], $default);
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        $id = $this->id($key);
        $this->items[$id] = [$ttl > 0 ? $this->now() + $ttl : 0, $this->pack($value)];

        return true;
    }

    public function has(string $key): bool
    {
        $id = $this->id($key);
        if (!array_key_exists($id, $this->items)) {
            return false;
        }
        if ($this->isExpired($this->items[$id][0])) {
            unset($this->items[$id]);

            return false;
        }

        return true;
    }

    public function delete(string $key): bool
    {
        $id = $this->id($key);
        if (!array_key_exists($id, $this->items)) {
            return false;
        }
        unset($this->items[$id]);

        return true;
    }

    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    public function increment(string $key, int $step = 1): int
    {
        $id = $this->id($key);
        $expireAt = 0;
        $current = 0;

        if (array_key_exists($id, $this->items)) {
            $entry = $this->items[$id];
            if (!$this->isExpired($entry[0])) {
                $expireAt = $entry[0];
                $current = $this->asCounter($this->unpack($entry[1], 0));
            }
        }

        $next = $current + $step;
        $this->items[$id] = [$expireAt, $this->pack($next)];

        return $next;
    }

    /**
     * 已缓存键数量（含已过期但尚未被读到的；自检/调试用，不进 CacheInterface）。
     */
    public function count(): int
    {
        return count($this->items);
    }

    private function isExpired(int $expireAt): bool
    {
        return $expireAt > 0 && $expireAt <= $this->now();
    }
}
