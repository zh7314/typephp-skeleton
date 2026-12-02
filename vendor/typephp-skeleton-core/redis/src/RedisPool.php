<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis;

use Swoole\Coroutine\Channel;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Redis\Exception\RedisException;
use TypePhpSkeleton\Redis\Exception\RedisPoolTimeoutException;

/**
 * Redis 协程连接池（C1），结构与 `Database\ConnectionPool`（B1）一致。
 *
 * 为什么 Redis 也要池：RESP 是**有状态**的请求-响应协议，两个协程同时往一条连接写命令、
 * 再各自读回复，回复就会串到别的协程手里（$A 的命令拿到 $B 的结果）。
 * 所以每个协程必须独占一条连接；池化只是为了不每次都 TCP 三次握手。
 *
 * 非协程环境（CLI / PHPUnit）不建池：直接给新连接，调用方在 `Redis::command()` 里
 * put/discard，行为与协程路径一致。
 */
final class RedisPool
{
    /**
     * ⚠️ 类型必须写完整类名，不能写 `?self`：AOT 会把属性类型里的 `self` 解析成
     * `TypePhpSkeleton\Redis\self`，二进制运行时抛「class ... is undefined」
     * （2026-12-02 实测：/api/test/redis 与 /api/test/cache 双双 500）。
     */
    private static ?RedisPool $pool = null;

    private ?Channel $idle = null;

    private int $total = 0;

    private int $borrowed = 0;
    private int $waited = 0;
    private int $created = 0;
    private int $discarded = 0;

    private function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $password,
        private readonly int $database,
        private readonly int $min,
        private readonly int $max,
        private readonly float $timeoutSeconds,
    ) {
    }

    public static function instance(): self
    {
        if (self::$pool !== null) {
            return self::$pool;
        }

        $pool = new RedisPool(
            (string) Repository::get('redis.host', '127.0.0.1'),
            (int) Repository::get('redis.port', 6379),
            (string) Repository::get('redis.password', ''),
            (int) Repository::get('redis.database', 0),
            max(0, (int) Repository::get('redis.pool_min', 2)),
            max(1, (int) Repository::get('redis.pool_max', 16)),
            1.0 * (int) Repository::get('redis.timeout', 2),
        );
        self::$pool = $pool;

        return $pool;
    }

    /** 仅测试用：丢弃进程内单例（配置变了要重建） */
    public static function reset(): void
    {
        self::$pool = null;
    }

    public function get(): RedisConnection
    {
        if (!self::inCoroutine()) {
            $this->borrowed++;
            $this->created++;

            return $this->makeConnection();
        }

        $this->ensureChannel();

        $conn = $this->idle->pop(0.0001);
        if ($conn instanceof RedisConnection) {
            $this->borrowed++;

            return $conn;
        }

        if ($this->total < $this->max) {
            $this->total++;
            $this->borrowed++;
            $this->created++;

            return $this->makeConnection();
        }

        $this->waited++;
        $conn = $this->idle->pop($this->timeoutSeconds);
        if ($conn instanceof RedisConnection) {
            $this->borrowed++;

            return $conn;
        }

        throw new RedisPoolTimeoutException(sprintf(
            'redis pool timeout: %s:%d, max=%d, waited=%.1fs',
            $this->host,
            $this->port,
            $this->max,
            $this->timeoutSeconds
        ));
    }

    public function put(RedisConnection $conn): void
    {
        if ($this->idle === null) {
            $conn->close();

            return;
        }
        if ($conn->bufferEmpty() && $this->idle->push($conn, 0.0001)) {
            return;
        }
        // 空闲队列满 / 连接里有残留字节：直接关掉，别把脏状态塞回池子
        $conn->close();
        $this->total = max(0, $this->total - 1);
    }

    public function discard(RedisConnection $conn): void
    {
        $this->discarded++;
        $conn->close();
        if ($this->idle !== null) {
            $this->total = max(0, $this->total - 1);
        }
    }

    /** @return array<string, int|float|string> */
    public function stats(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'total' => $this->total,
            'idle' => $this->idle !== null ? $this->idle->length() : 0,
            'max' => $this->max,
            'min' => $this->min,
            'borrowed' => $this->borrowed,
            'waited' => $this->waited,
            'created' => $this->created,
            'discarded' => $this->discarded,
        ];
    }

    private function makeConnection(): RedisConnection
    {
        $conn = new RedisConnection(
            $this->host,
            $this->port,
            $this->password,
            $this->database,
            $this->timeoutSeconds
        );
        try {
            $conn->connect();
        } catch (RedisException $e) {
            $conn->close();
            throw $e;
        }

        return $conn;
    }

    private function ensureChannel(): void
    {
        if ($this->idle !== null) {
            return;
        }
        $this->idle = new Channel($this->max);
        for ($i = 0; $i < $this->min; $i++) {
            $this->idle->push($this->makeConnection());
            $this->total++;
            $this->created++;
        }
    }

    private static function inCoroutine(): bool
    {
        if (!\extension_loaded('swoole')) {
            return false;
        }

        return \Swoole\Coroutine::getCid() > 0;
    }
}
