<?php

declare(strict_types=1);

namespace TypePhpSkeleton\RateLimiter;

use TypePhpSkeleton\Redis\Redis;

/**
 * Redis 固定窗口计数（C6）：`INCR` + 首次写入时 `EXPIRE`，用一段 Lua 合成**一次往返**。
 *
 * 为什么是 Lua 而不是把命令顺序发：
 * - **省往返**：原实现 `INCR` → 首次 `EXPIRE` → `TTL` 要 2–3 次往返（实测单次约 60–80 µs），
 *   限流是每个请求都要过的路径，一次往返就是几十到几百微秒；
 * - **真原子**：原实现「`INCR` 之后才 `EXPIRE`」之间若进程退出，键会永久没有 TTL
 *   （计数永不过期＝把用户永久限死）；同窗口并发时也可能两个协程都看到 `count == 1`
 *   而重复 `EXPIRE`。脚本在服务端一次跑完，这两个窗口都不存在。
 *
 * 只声明 1 个 key，Redis Cluster 下也不会踩跨槽。
 */
final class RedisStore implements RateLimitStoreInterface
{
    /** 计数 + 补 TTL，返回 `{count, ttl}`；`ttl < 0` 说明键没有 TTL（手工塞的/旧数据），一并补上。 */
    private const SCRIPT_HIT = <<<'LUA'
local n = redis.call('INCR', KEYS[1])
local t = redis.call('TTL', KEYS[1])
if n == 1 or t < 0 then
    redis.call('EXPIRE', KEYS[1], ARGV[1])
    t = redis.call('TTL', KEYS[1])
end
return {n, t}
LUA;

    /** 只读：`{count, ttl}`；键不存在或值不是整数时返回 `{0, 0}`（与旧实现的 `(int)` 语义一致）。 */
    private const SCRIPT_PEEK = <<<'LUA'
local v = redis.call('GET', KEYS[1])
if not v then return {0, 0} end
local n = tonumber(v)
if not n then return {0, 0} end
n = math.floor(n)
if n <= 0 then return {n, 0} end
local t = redis.call('TTL', KEYS[1])
if t < 0 then t = 0 end
return {n, t}
LUA;

    public function __construct(private readonly string $prefix = 'rate:')
    {
    }

    /**
     * @return array{count: int, ttl: int}
     */
    public function hit(string $key, int $window): array
    {
        $reply = Redis::evalScript(self::SCRIPT_HIT, [$this->prefix . $key], [max(1, $window)]);

        return [
            'count' => is_array($reply) ? (int) ($reply[0] ?? 0) : 0,
            'ttl' => is_array($reply) ? max(0, (int) ($reply[1] ?? 0)) : 0,
        ];
    }

    /**
     * @return array{count: int, ttl: int}
     */
    public function peek(string $key): array
    {
        $reply = Redis::evalScript(self::SCRIPT_PEEK, [$this->prefix . $key]);

        return [
            'count' => is_array($reply) ? (int) ($reply[0] ?? 0) : 0,
            'ttl' => is_array($reply) ? max(0, (int) ($reply[1] ?? 0)) : 0,
        ];
    }

    public function clear(string $key): void
    {
        Redis::del([$this->prefix . $key]);
    }
}
