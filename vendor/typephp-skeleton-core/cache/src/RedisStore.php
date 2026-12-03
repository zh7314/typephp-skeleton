<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Exception\RedisException;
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

    /**
     * 直接 `INCRBY`，不再先 `GET` 判类型。
     *
     * 旧实现是 `GET` → 判是不是整数 → `INCRBY`，为了兼容「键里先 set 过字符串」这一种情况，
     * 让**每一次自增**都多付一次往返（实测约 60–80 µs），而且 `GET` 与 `INCRBY` 之间
     * 值可能被别的协程改掉（读到整数、写时已不是整数）。
     *
     * 现在只在 `INCRBY` 真的因为「不是整数」失败时才回退成 `SET`；`WRONGTYPE`
     * （键是 hash/list）继续抛出，不把结构型键悄悄改成字符串。
     */
    public function increment(string $key, int $step = 1): int
    {
        $id = $this->id($key);

        try {
            return (int) Redis::incr($id, $step);
        } catch (RedisException $e) {
            if (!str_contains($e->getMessage(), 'not an integer')) {
                throw $e;
            }

            Redis::set($id, (string) $step);

            return $step;
        }
    }
}
