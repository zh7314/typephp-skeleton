<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache;

use TypePhpSkeleton\Cache\Exception\InvalidCacheKey;
use TypePhpSkeleton\Cache\Exception\InvalidCacheValue;
use TypePhpSkeleton\Contracts\CacheInterface;

/**
 * 存储基类（C2）：把「键前缀 / 值编码 / 过期判断 / 计数器」这些三存储共有的语义收在一处。
 *
 * 值编码用**带类型标记的字符串**而不是 `serialize()`：
 * - `serialize()` 在 AOT 下要还原对象模型，跨进程回来的类身份不可靠；缓存只收标量与数组。
 * - 整数存成**裸十进制**（`123`），这样 Redis 存储可以直接用 `INCRBY` 做原子自增，
 *   其他类型一律带前缀（`s:` 字符串 / `f:` 浮点 / `b:` 布尔 / `n` null / `a:` 数组），不会与整数混淆。
 * - `decrement()` 统一实现为 `increment(-step)`：Redis `INCRBY -1` 本身就是原子的，不必再写一份。
 */
abstract class Store implements CacheInterface
{
    /** 键加前缀后的长度上限（字节） */
    private const MAX_KEY_LENGTH = 191;

    protected readonly string $prefix;

    public function __construct(string $prefix = '')
    {
        $this->prefix = $prefix;
    }

    /**
     * 永久缓存（`set($key, $value, 0)` 的语义别名）。
     */
    final public function forever(string $key, mixed $value): bool
    {
        return $this->set($key, $value, 0);
    }

    /**
     * 计数器自减。允许减到负数（与 Redis DECRBY 一致），需要「不为负」由调用方裁剪。
     */
    public function decrement(string $key, int $step = 1): int
    {
        return $this->increment($key, -$step);
    }

    /**
     * 当前时间戳。子类可覆盖以便测试过期逻辑（不必真的 sleep）。
     */
    protected function now(): int
    {
        return time();
    }

    /**
     * 拼完整键并校验长度；三种存储共用同一套键规则，迁移存储时不会出现「键超长只在某一端报错」。
     */
    final protected function id(string $key): string
    {
        if ($key === '') {
            throw new InvalidCacheKey('cache key must not be empty');
        }

        $id = $this->prefix . $key;
        if (strlen($id) > self::MAX_KEY_LENGTH) {
            throw new InvalidCacheKey('cache key too long: ' . strlen($id) . ' bytes');
        }

        return $id;
    }

    final protected function pack(mixed $value): string
    {
        if ($value === null) {
            return 'n';
        }
        if (is_bool($value)) {
            return $value ? 'b:1' : 'b:0';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return 'f:' . $this->encodeJson($value);
        }
        if (is_string($value)) {
            return 's:' . $value;
        }
        if (is_array($value)) {
            return 'a:' . $this->encodeJson($value);
        }

        throw new InvalidCacheValue('cache only accepts scalar or array, got ' . get_debug_type($value));
    }

    final protected function unpack(string $raw, mixed $default): mixed
    {
        if ($raw === 'n') {
            return null;
        }
        if (str_starts_with($raw, 'b:')) {
            return $raw === 'b:1';
        }
        if (str_starts_with($raw, 's:')) {
            return substr($raw, 2);
        }
        if (str_starts_with($raw, 'f:')) {
            return (float) substr($raw, 2);
        }
        if (str_starts_with($raw, 'a:')) {
            $decoded = json_decode(substr($raw, 2), true);
            if (!is_array($decoded)) {
                return $default;
            }

            return $decoded;
        }
        if (preg_match('/^-?\d+$/', $raw) === 1) {
            return (int) $raw;
        }

        // 落盘内容被手改或版本不兼容：当作未命中，不把脏值抛给业务
        return $default;
    }

    /**
     * 把任意值转成整数计数基准：非整数（含未命中）一律当 0。
     */
    final protected function asCounter(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    private function encodeJson(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($encoded)) {
            throw new InvalidCacheValue('value is not JSON encodable: ' . json_last_error_msg());
        }

        return $encoded;
    }
}
