<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session;

use TypePhpSkeleton\Contracts\SessionHandlerInterface;
use TypePhpSkeleton\Redis\Redis;

/**
 * Redis 会话处理器：多实例部署的默认选择。
 *
 * 与文件实现的差别只有一个：**过期交给 Redis**（`SET ... EX`），不再需要 `gc()`。
 * 所以 `gc()` 直接返回 0——TTL 到点键自己消失，抢占式 GC 反而是多余的。
 *
 * 键 = `session.redis_prefix + <id>`；ID 来自 cookie，必须先过 `Session::isValidId()`，
 * 否则外部可以构造任意键名去读写同实例里别的业务数据。
 */
final class RedisSessionHandler implements SessionHandlerInterface
{
    public function __construct(
        private readonly string $prefix,
        private readonly int $lifetime,
    ) {
    }

    public function read(string $id): string
    {
        if (!Session::isValidId($id)) {
            return '';
        }
        $value = Redis::get($this->key($id));

        return is_string($value) ? $value : '';
    }

    public function write(string $id, string $data): bool
    {
        if (!Session::isValidId($id)) {
            return false;
        }

        return Redis::set($this->key($id), $data, $this->lifetime > 0 ? $this->lifetime : null);
    }

    public function destroy(string $id): bool
    {
        if (!Session::isValidId($id)) {
            return false;
        }

        return Redis::del([$this->key($id)]) > 0;
    }

    /**
     * Redis 靠 TTL 过期，没有需要扫描的垃圾。
     */
    public function gc(int $maxLifetime): int
    {
        return 0;
    }

    private function key(string $id): string
    {
        return $this->prefix . $id;
    }
}
