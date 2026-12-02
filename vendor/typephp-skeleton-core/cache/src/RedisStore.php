<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Redis;

/**
 * Redis 存储：多实例共享缓存、限流计数的默认落点。
 *
 * 取值编码与 Array/File 完全一致（整数是裸十进制），因此 `increment()` 能直接落到
 * `INCRBY`/`DECRBY` 上——**这是三种存储里唯一严格原子的计数器**，限流必须用它。
 *
 * 键前缀分两层：本存储的 `cache.prefix`（业务隔离）+ `redis.key_prefix`（项目隔离），
 * 由 `Redis` 门面负责后者，所以这里只拼前者。
 */
final class RedisStore extends Store
{
    public function get(string $key, mixed $default = null): mixed
    {
        $raw = Redis::get($this->id($key));
        if ($raw === null) {
            return $default;
        }

        return $this->unpack($raw, $default);
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        return Redis::set($this->id($key), $this->pack($value), $ttl > 0 ? $ttl : null);
    }

    public function has(string $key): bool
    {
        return Redis::exists($this->id($key));
    }

    public function delete(string $key): bool
    {
        return Redis::del([$this->id($key)]) > 0;
    }

    /**
     * 只清本存储前缀下的键。
     *
     * `KEYS` 在大实例上会阻塞 Redis，这里只用于开发/自检；生产清理请按业务键精确删除，
     * 或走 `SCAN` 游标（等 C6 限流落地时一并补）。
     */
    public function clear(): bool
    {
        $scanPrefix = (string) Repository::get('redis.key_prefix', '') . $this->prefix;
        $keys = Redis::command('keys', [$scanPrefix === '' ? '*' : $scanPrefix . '*']);
        if (!is_array($keys) || $keys === []) {
            return true;
        }

        /** @var list<string> $rawKeys */
        $rawKeys = array_map(static fn (mixed $k): string => (string) $k, $keys);

        // 已经带全前缀，用不做前缀的 command() 下发，避免二次拼前缀
        Redis::command('del', $rawKeys);

        return true;
    }

    public function increment(string $key, int $step = 1): int
    {
        $id = $this->id($key);
        $raw = Redis::get($id);

        // 未命中 / 已是整数：交给 INCRBY，原子且并发安全
        if ($raw === null || preg_match('/^-?\d+$/', $raw) === 1) {
            return Redis::incr($id, $step);
        }

        // 现存值不是整数（例如先 set 了字符串）：覆盖成新计数，语义与 Array/File 一致
        Redis::set($id, (string) $step);

        return $step;
    }
}
