<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 缓存契约。
 *
 * Array/File 实现由 cache 包提供；Redis 实现由 redis 包提供。
 */
interface CacheInterface
{
    public function get(string $key, mixed $default = null): mixed;

    /** $ttl 秒，0 表示不过期 */
    public function set(string $key, mixed $value, int $ttl = 0): bool;

    public function has(string $key): bool;

    public function delete(string $key): bool;

    public function clear(): bool;

    public function increment(string $key, int $step = 1): int;
}
