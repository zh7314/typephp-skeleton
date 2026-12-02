<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Captcha\Tests\Fixtures;

use TypePhpSkeleton\Contracts\CacheInterface;

/**
 * 测试替身：可控时钟 + 记录写入的缓存。
 *
 * 不依赖 cache 包（captcha 只认 `CacheInterface`），过期语义与真实实现保持同一套：
 * `expires_at <= now` 即失效。
 */
final class FakeCache implements CacheInterface
{
    /** @var array<string, array{value: mixed, expires_at: int}> */
    public array $items = [];

    /** @var list<array{key: string, ttl: int}> */
    public array $setCalls = [];

    public int $now = 1_700_000_000;

    /** 关掉后仍返回已过期的记录，用来验证服务层自己判 `expires_at` 的兜底 */
    public bool $purgeExpiredOnRead = true;

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->has($key)) {
            return $default;
        }

        return $this->items[$key]['value'];
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        $this->setCalls[] = ['key' => $key, 'ttl' => $ttl];
        $this->items[$key] = [
            'value' => $value,
            'expires_at' => $ttl > 0 ? $this->now + $ttl : 0,
        ];

        return true;
    }

    public function has(string $key): bool
    {
        if (!array_key_exists($key, $this->items)) {
            return false;
        }
        $expiresAt = $this->items[$key]['expires_at'];
        if ($expiresAt > 0 && $expiresAt <= $this->now) {
            if ($this->purgeExpiredOnRead) {
                unset($this->items[$key]);

                return false;
            }

            return true;
        }

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    public function increment(string $key, int $step = 1): int
    {
        $current = (int) $this->get($key, 0) + $step;
        $ttl = 0;
        if (isset($this->items[$key]) && $this->items[$key]['expires_at'] > 0) {
            $ttl = $this->items[$key]['expires_at'] - $this->now;
        }
        $this->set($key, $current, max(0, $ttl));

        return $current;
    }

    /** 让时间前进（秒） */
    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
