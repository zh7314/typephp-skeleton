<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache;

use TypePhpSkeleton\Cache\Exception\CacheException;

/**
 * 文件存储：一键一文件（`sha1(键).cache`），文件头一行过期时间戳，正文是编码后的值。
 *
 * 为什么 sha1 而不是直接把键名当文件名：键里可能含 `/`、中文、超长串，
 * 直接落盘会遇到路径穿越与文件名长度限制；哈希后文件名固定 40 字符，长度问题一次消失。
 *
 * 并发取舍：写入走「临时文件 + `rename()`」，读到的永远是完整文件（同分区 rename 原子）；
 * 但 `increment()` 是读-改-写，**不是严格原子**——需要精确计数的限流请用 `redis` 存储。
 * 不加 `flock` 是因为 Swoole 钩子对它的协程化支持不保证，阻塞在锁上会拖住整个 worker。
 */
final class FileStore extends Store
{
    private const EXTENSION = '.cache';

    private readonly string $directory;

    public function __construct(string $directory, string $prefix = '')
    {
        parent::__construct($prefix);

        $trimmed = rtrim($directory, '/\\');
        if ($trimmed === '') {
            throw new CacheException('cache directory must not be empty');
        }
        $this->directory = $trimmed;

        if (!is_dir($this->directory) && !mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new CacheException('cache directory is not creatable: ' . $this->directory);
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $path = $this->pathFor($key);
        $entry = $this->readEntry($path);
        if ($entry === null) {
            return $default;
        }
        if ($this->isExpired($entry[0])) {
            @unlink($path);

            return $default;
        }

        return $this->unpack($entry[1], $default);
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        $payload = $this->pack($value);
        $expireAt = $ttl > 0 ? $this->now() + $ttl : 0;

        return $this->writeEntry($this->pathFor($key), $expireAt, $payload);
    }

    public function has(string $key): bool
    {
        $path = $this->pathFor($key);
        $entry = $this->readEntry($path);
        if ($entry === null) {
            return false;
        }
        if ($this->isExpired($entry[0])) {
            @unlink($path);

            return false;
        }

        return true;
    }

    public function delete(string $key): bool
    {
        $path = $this->pathFor($key);
        if (!is_file($path)) {
            return false;
        }

        return @unlink($path) === true;
    }

    public function clear(): bool
    {
        $ok = true;
        foreach (['*.cache', '*.tmp'] as $pattern) {
            $files = glob($this->directory . DIRECTORY_SEPARATOR . $pattern);
            if (!is_array($files)) {
                continue;
            }
            foreach ($files as $file) {
                if (!@unlink($file)) {
                    $ok = false;
                }
            }
        }

        return $ok;
    }

    public function increment(string $key, int $step = 1): int
    {
        $path = $this->pathFor($key);
        $entry = $this->readEntry($path);
        $expireAt = 0;
        $current = 0;

        if ($entry !== null && !$this->isExpired($entry[0])) {
            $expireAt = $entry[0];
            $current = $this->asCounter($this->unpack($entry[1], 0));
        }

        $next = $current + $step;
        if (!$this->writeEntry($path, $expireAt, $this->pack($next))) {
            throw new CacheException('cache write failed: ' . $path);
        }

        return $next;
    }

    /**
     * 存储目录（自检/运维展示用）。
     */
    public function directory(): string
    {
        return $this->directory;
    }

    private function pathFor(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . sha1($this->id($key)) . self::EXTENSION;
    }

    private function writeEntry(string $path, int $expireAt, string $payload): bool
    {
        $tmp = $path . '.' . (string) random_int(100000, 999999) . '.tmp';
        $body = (string) $expireAt . "\n" . $payload;

        if (@file_put_contents($tmp, $body) !== strlen($body)) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /**
     * @return array{0: int, 1: string}|null [过期时间戳, 编码后的值]
     */
    private function readEntry(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $body = @file_get_contents($path);
        if (!is_string($body)) {
            return null;
        }
        $pos = strpos($body, "\n");
        if ($pos === false) {
            return null;
        }

        return [(int) substr($body, 0, $pos), substr($body, $pos + 1)];
    }

    private function isExpired(int $expireAt): bool
    {
        return $expireAt > 0 && $expireAt <= $this->now();
    }
}
