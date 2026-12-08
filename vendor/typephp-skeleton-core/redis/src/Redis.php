<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis;

use TypePhpSkeleton\Config\Repository;

/**
 * Redis 门面（C1）：`Redis::command()` 通用入口 + 常用命令的显式方法。
 *
 * 三条约定：
 * 1. **不提供 `__call`**。动态命令名在 AOT 下要么走 Zend 回退（慢），要么漏编；
 *    而且拼错命令名只有运行时才知道。需要新命令就加一个显式方法——多写十行，少一类事故。
 * 2. **键前缀只在门面层加**（`redis.key_prefix`），`command()` 原样下发，
 *    这样 cache / session 用同一套前缀规则，而运维手工排查时也能用裸键。
 * 3. **取连接 → 执行 → put/discard 用 try/finally**：`finally` 在 AOT 下确实会跑
 *    （B2 的慢查询计时已验证过），异常路径把连接丢进 discard，不把半死连接塞回池子。
 */
final class Redis
{
    /**
     * 通用命令入口（不做键前缀、不做类型转换）。
     *
     * @param list<string|int|float> $args
     */
    public static function command(string $name, array $args = []): mixed
    {
        $pool = RedisPool::instance();
        $conn = $pool->get();
        $alive = false;
        $result = null;
        try {
            $result = $conn->command($name, $args);
            $alive = true;
        } finally {
            if ($alive) {
                $pool->put($conn);
            } else {
                $pool->discard($conn);
            }
        }

        return $result;
    }

    // ---------------------------------------------------------------- 字符串

    public static function get(string $key): ?string
    {
        $value = self::command('get', [self::key($key)]);

        return is_string($value) ? $value : null;
    }

    /**
     * @param int|null $ttlSeconds 传了就带 `EX`（秒级过期）
     */
    public static function set(string $key, string $value, ?int $ttlSeconds = null): bool
    {
        $args = [self::key($key), $value];
        if ($ttlSeconds !== null && $ttlSeconds > 0) {
            $args[] = 'EX';
            $args[] = $ttlSeconds;
        }

        return self::command('set', $args) === 'OK';
    }

    /** @param list<string> $keys */
    public static function del(array $keys): int
    {
        if ($keys === []) {
            return 0;
        }

        return (int) self::command('del', self::keys($keys));
    }

    public static function exists(string $key): bool
    {
        return (int) self::command('exists', [self::key($key)]) > 0;
    }

    public static function expire(string $key, int $ttlSeconds): bool
    {
        return (int) self::command('expire', [self::key($key), $ttlSeconds]) === 1;
    }

    /** @return int 剩余秒数；-1 永不过期，-2 键不存在 */
    public static function ttl(string $key): int
    {
        return (int) self::command('ttl', [self::key($key)]);
    }

    public static function incr(string $key, int $by = 1): int
    {
        if ($by === 1) {
            return (int) self::command('incr', [self::key($key)]);
        }

        return (int) self::command('incrby', [self::key($key), $by]);
    }

    public static function decr(string $key, int $by = 1): int
    {
        if ($by === 1) {
            return (int) self::command('decr', [self::key($key)]);
        }

        return (int) self::command('decrby', [self::key($key), $by]);
    }

    // ---------------------------------------------------------------- 哈希

    /** @param array<string, string|int|float> $fieldValues */
    public static function hSet(string $key, array $fieldValues): int
    {
        if ($fieldValues === []) {
            return 0;
        }
        $args = [self::key($key)];
        foreach ($fieldValues as $field => $value) {
            $args[] = (string) $field;
            $args[] = (string) $value;
        }

        return (int) self::command('hset', $args);
    }

    public static function hGet(string $key, string $field): ?string
    {
        $value = self::command('hget', [self::key($key), $field]);

        return is_string($value) ? $value : null;
    }

    /** @return array<string, string> */
    public static function hGetAll(string $key): array
    {
        $raw = self::command('hgetall', [self::key($key)]);
        if (!is_array($raw)) {
            return [];
        }

        // RESP 把哈希摊平成 [field, value, field, value]（Redis 7 起也可能给 map 形式）
        $result = [];
        $count = count($raw);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            $result[(string) $raw[$i]] = (string) $raw[$i + 1];
        }

        return $result;
    }

    public static function hDel(string $key, string $field): int
    {
        return (int) self::command('hdel', [self::key($key), $field]);
    }

    // ---------------------------------------------------------------- 列表

    /** @param list<string|int|float> $values */
    public static function lPush(string $key, array $values): int
    {
        if ($values === []) {
            return 0;
        }

        return (int) self::command('lpush', array_merge([self::key($key)], $values));
    }

    /** @param list<string|int|float> $values */
    public static function rPush(string $key, array $values): int
    {
        if ($values === []) {
            return 0;
        }

        return (int) self::command('rpush', array_merge([self::key($key)], $values));
    }

    /** @return list<string> */
    public static function lRange(string $key, int $start = 0, int $stop = -1): array
    {
        $raw = self::command('lrange', [self::key($key), $start, $stop]);
        if (!is_array($raw)) {
            return [];
        }

        /** @var list<string> $values */
        $values = array_map(static fn (mixed $v): string => (string) $v, $raw);

        return $values;
    }

    public static function lPop(string $key): ?string
    {
        $value = self::command('lpop', [self::key($key)]);

        return is_string($value) ? $value : null;
    }

    public static function lLen(string $key): int
    {
        return (int) self::command('llen', [self::key($key)]);
    }

    /**
     * 裁剪列表到闭区间 `[$start, $stop]`（负数从尾部计数）。
     */
    public static function lTrim(string $key, int $start, int $stop): bool
    {
        return self::command('ltrim', [self::key($key), $start, $stop]) === 'OK';
    }

    // ---------------------------------------------------------------- 集合

    /** @param list<string|int|float> $members */
    public static function sAdd(string $key, array $members): int
    {
        if ($members === []) {
            return 0;
        }

        return (int) self::command('sadd', array_merge([self::key($key)], $members));
    }

    public static function sRem(string $key, array $members): int
    {
        if ($members === []) {
            return 0;
        }

        return (int) self::command('srem', array_merge([self::key($key)], $members));
    }

    /** @return list<string> */
    public static function sMembers(string $key): array
    {
        $raw = self::command('smembers', [self::key($key)]);
        if (!is_array($raw)) {
            return [];
        }

        /** @var list<string> $values */
        $values = array_map(static fn (mixed $v): string => (string) $v, $raw);

        return $values;
    }

    public static function sIsMember(string $key, string $member): bool
    {
        return (int) self::command('sismember', [self::key($key), $member]) === 1;
    }

    // ---------------------------------------------------------------- 发布订阅

    /**
     * 发布一条消息，返回收到该消息的订阅端数量。
     *
     * 频道名同样加键前缀（pub/sub 频道与键共用一个命名空间视角，隔离多项目更省心）；
     * 订阅端必须用同一个前缀，见 `Server\Relay\SseRelay`。
     */
    public static function publish(string $channel, string $message): int
    {
        return (int) self::command('publish', [self::key($channel), $message]);
    }

    // ---------------------------------------------------------------- 脚本

    /**
     * 执行 Lua 脚本（`EVAL`）：把「读 → 判断 → 写」合成**一次往返**，并且天然原子。
     *
     * 用它是为了替代 pipeline：本项目缺的从来不是「一次发多条」，而是
     * 「固定窗口计数这类复合操作要 2–3 次 RTT 才能做完」（实测单次往返约 60–80 µs）。
     * 脚本在服务端一次跑完，既省往返，又消掉「INCR 之后 EXPIRE 之前被别的协程插进来」
     * 那类窗口——pipeline 只能省往返，不能消窗口。
     *
     * 不提供无约束的 pipeline 对象：一次写多命令、读多回复时，只要中途异常就可能有半包残留在
     * 连接缓冲里，必须整条连接 `discard`，这个约束交给调用方很容易写错。
     *
     * @param list<string> $keys 会被加 `redis.key_prefix`
     * @param list<string|int|float> $args
     */
    public static function evalScript(string $script, array $keys = [], array $args = []): mixed
    {
        return self::command('eval', array_merge([$script, count($keys)], self::keys($keys), $args));
    }

    // ---------------------------------------------------------------- 运维

    public static function ping(): bool
    {
        return self::command('ping') === 'PONG';
    }

    /** @return array<string, int|float|string> */
    public static function stats(): array
    {
        return RedisPool::instance()->stats();
    }

    private static function key(string $key): string
    {
        $prefix = (string) Repository::get('redis.key_prefix', '');

        return $prefix === '' ? $key : $prefix . $key;
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private static function keys(array $keys): array
    {
        $prefixed = [];
        foreach ($keys as $key) {
            $prefixed[] = self::key($key);
        }

        return $prefixed;
    }
}
