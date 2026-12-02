<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache;

use TypePhpSkeleton\Cache\Exception\CacheException;
use TypePhpSkeleton\Config\Repository;

/**
 * 缓存门面（C2）：`Cache::store('redis')->get($key)`，不传存储名时读 `cache.store` 配置。
 *
 * 存储实例**进程级复用**：FileStore 要缓存目录校验结果、RedisStore 无所谓但没必要每次重建，
 * 而且同一个进程里对同一存储拿到不同实例会让「数组存储在请求内共享」这条语义失效。
 * 测试用 `reset()` 清掉实例，`forget()` 清单个。
 */
final class Cache
{
    /** @var array<string, Store> */
    private static array $stores = [];

    public static function store(?string $name = null): Store
    {
        $resolved = $name ?? (string) Repository::get('cache.store', 'file');
        if (array_key_exists($resolved, self::$stores)) {
            return self::$stores[$resolved];
        }

        $store = self::make($resolved);
        self::$stores[$resolved] = $store;

        return $store;
    }

    /**
     * 已创建的存储（自检/调试展示用）。
     *
     * @return list<string>
     */
    public static function stores(): array
    {
        return array_keys(self::$stores);
    }

    public static function forget(string $name): void
    {
        unset(self::$stores[$name]);
    }

    public static function reset(): void
    {
        self::$stores = [];
    }

    /**
     * `switch` 里全部 `return`（TypePHP 红线：非空 case 必须显式终止），
     * 类名写成字面量而不是 `new ('TypePhpSkeleton\\Cache\\' . ucfirst($name))`——
     * 动态类名 AOT 看不见，会在二进制里变成「类不存在」。
     */
    private static function make(string $name): Store
    {
        $prefix = (string) Repository::get('cache.prefix', '');

        switch ($name) {
            case 'array':
                return new ArrayStore($prefix);
            case 'file':
                $path = (string) Repository::get('cache.path', 'runtime/cache');

                return new FileStore($path, $prefix);
            case 'redis':
                return new RedisStore($prefix);
            default:
                throw new CacheException('unknown cache store: ' . $name);
        }
    }
}
