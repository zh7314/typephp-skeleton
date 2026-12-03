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
 * 生命周期与 MySQL 池同构：借出前按空闲时长探活（`PING`，见 `RedisConnection::isAlive()`），
 * `sweep()` 定时把空闲过久的连接关回 `min`。判据是 `redis.pool_probe_seconds` /
 * `redis.pool_max_idle_seconds`。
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

    /** 探活次数 / 探活发现死连接的次数 */
    private int $probed = 0;
    private int $replaced = 0;

    /** @var array<int, float> spl_object_id(RedisConnection) => 归还时刻 */
    private array $lastUsed = [];

    private function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $password,
        private readonly int $database,
        private readonly int $min,
        private readonly int $max,
        private readonly float $timeoutSeconds,
        private readonly float $probeSeconds = 30.0,
        private readonly float $maxIdleSeconds = 120.0,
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
            (float) Repository::get('redis.pool_probe_seconds', 30),
            (float) Repository::get('redis.pool_max_idle_seconds', 120),
        );
        self::$pool = $pool;

        return $pool;
    }

    /** 仅测试用：丢弃进程内单例（配置变了要重建） */
    public static function reset(): void
    {
        self::$pool = null;
    }

    /** 定时收缩（kernel 的维护定时器调用）；还没建池时什么都不做 */
    public static function sweepAll(): int
    {
        return self::$pool === null ? 0 : self::$pool->sweep();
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

            return $this->reuse($conn);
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

            return $this->reuse($conn);
        }

        throw new RedisPoolTimeoutException(sprintf(
            'redis pool timeout: %s:%d, max=%d, waited=%.1fs',
            $this->host,
            $this->port,
            $this->max,
            $this->timeoutSeconds
        ));
    }

    /** 复用空闲连接：空闲超过 probe 阈值的先 PING，死了就地换一条（对调用方透明） */
    private function reuse(RedisConnection $conn): RedisConnection
    {
        $id = spl_object_id($conn);
        $last = $this->lastUsed[$id] ?? 0.0;
        unset($this->lastUsed[$id]);

        if ($last > 0.0 && microtime(true) - $last <= $this->probeSeconds) {
            return $conn;
        }

        $this->probed++;
        if ($conn->isAlive()) {
            return $conn;
        }

        $this->replaced++;
        $this->discarded++;
        $this->created++;
        $conn->close();
        $conn = null;

        return $this->makeConnection();
    }

    public function put(RedisConnection $conn): void
    {
        if ($this->idle === null) {
            $conn->close();

            return;
        }
        $id = spl_object_id($conn);
        if ($conn->bufferEmpty()) {
            $this->lastUsed[$id] = microtime(true);
            if ($this->idle->push($conn, 0.0001)) {
                return;
            }
            unset($this->lastUsed[$id]);
        }
        // 空闲队列满 / 连接里有残留字节：直接关掉，别把脏状态塞回池子
        $conn->close();
        $this->total = max(0, $this->total - 1);
    }

    public function discard(RedisConnection $conn): void
    {
        $this->discarded++;
        unset($this->lastUsed[spl_object_id($conn)]);
        $conn->close();
        if ($this->idle !== null) {
            $this->total = max(0, $this->total - 1);
        }
    }

    /**
     * 关掉空闲超过 `maxIdleSeconds` 的连接，池不低于 `min`（与 MySQL 池同策略）。
     *
     * @return int 关掉的条数
     */
    public function sweep(int $limit = 8): int
    {
        if ($this->idle === null || $this->total <= $this->min) {
            return 0; // 没超过下界：没什么可收的
        }

        $now = microtime(true);
        $closed = 0;
        $keep = [];
        $checked = 0;

        while ($checked < $limit) {
            $conn = $this->idle->pop(0.0001);
            if (!$conn instanceof RedisConnection) {
                break;
            }
            $checked++;
            $id = spl_object_id($conn);
            $idleFor = $now - ($this->lastUsed[$id] ?? 0.0);

            if ($idleFor > $this->maxIdleSeconds && $this->total > $this->min) {
                unset($this->lastUsed[$id]);
                $this->total--;
                $closed++;
                $conn->close();
                continue;
            }
            $keep[] = $conn;
        }

        foreach ($keep as $conn) {
            $this->idle->push($conn, 0.0001);
        }

        return $closed;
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
            'probed' => $this->probed,
            'replaced' => $this->replaced,
            'probe_seconds' => $this->probeSeconds,
            'max_idle_seconds' => $this->maxIdleSeconds,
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
            $conn = $this->makeConnection();
            $this->lastUsed[spl_object_id($conn)] = microtime(true);
            $this->idle->push($conn);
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
