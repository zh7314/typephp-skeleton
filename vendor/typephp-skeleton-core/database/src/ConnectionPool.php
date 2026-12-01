<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database;

use PDO;
use Swoole\Coroutine\Channel;
use TypePhpSkeleton\Config\Repository;

/**
 * 协程连接池（B1）。
 *
 * 为什么必须池化：Swoole 的 PDO hook 是协程感知的，但**同一条物理连接被多个协程同时使用
 * 会破坏 MySQL 协议状态**，AOT 下直接终止进程（2026-12-01 压测实测：并发 ≥2 即崩，
 * RestartCount 16+）。所以每个协程必须独占一条连接，用完归还。
 *
 * 结构：
 * - 每个 serverId 一个池实例（进程内静态注册，不跨进程共享）；
 * - 空闲连接放 `Swoole\Coroutine\Channel`，天然带阻塞等待与超时；
 * - `total` 记录已建连接数（含借出的），不允许超过 max；
 * - 非协程环境（CLI / 单测）直接新建连接交给调用者，不入池，避免 Channel 缺失。
 *
 * 使用约定：**必须**成对调用 get()/put()，异常路径走 discard()（DB 门面已封装）。
 */
final class ConnectionPool
{
    /** @var array<int, self> */
    private static array $pools = [];

    private ?Channel $idle = null;

    /** 已建立连接数（含正在被借出的） */
    private int $total = 0;

    /** 借出次数 / 等待次数，用于观测 */
    private int $borrowed = 0;
    private int $waited = 0;
    private int $created = 0;
    private int $discarded = 0;

    private function __construct(
        private readonly int $serverId,
        private readonly int $min,
        private readonly int $max,
        private readonly float $timeoutSeconds,
    ) {
    }

    public static function forServer(int $serverId): self
    {
        if (isset(self::$pools[$serverId])) {
            return self::$pools[$serverId];
        }
        $pool = new self(
            $serverId,
            max(0, (int) Repository::get('database.pool_min', 4)),
            max(1, (int) Repository::get('database.pool_max', 32)),
            (float) Repository::get('database.timeout_seconds', 5),
        );
        self::$pools[$serverId] = $pool;
        return $pool;
    }

    public function get(): PDO
    {
        if (!self::inCoroutine()) {
            // 非协程（CLI / PHPUnit）：不复用，直接新建，调用方负责释放
            $this->borrowed++;
            $this->created++;
            return ConnectionFactory::make($this->serverId);
        }

        $this->ensureChannel();

        $pdo = $this->idle->pop(0.0001);
        if ($pdo instanceof PDO) {
            $this->borrowed++;
            return $pdo;
        }

        if ($this->total < $this->max) {
            $this->total++;
            $this->borrowed++;
            $this->created++;
            return ConnectionFactory::make($this->serverId);
        }

        // 池已满：等别的协程归还
        $this->waited++;
        $pdo = $this->idle->pop($this->timeoutSeconds);
        if ($pdo instanceof PDO) {
            $this->borrowed++;
            return $pdo;
        }

        throw new PoolTimeoutException(sprintf(
            'connection pool timeout: server=%d, max=%d, waited=%.1fs',
            $this->serverId,
            $this->max,
            $this->timeoutSeconds
        ));
    }

    public function put(PDO $pdo): void
    {
        if ($this->idle === null) {
            return; // 非池化连接：交给 GC
        }
        if (!$this->idle->push($pdo, 0.0001)) {
            // 空闲队列已满：收缩
            $this->total = max(0, $this->total - 1);
        }
    }

    /** 连接已损坏（SQL 异常）时丢弃，不归还，并释放占位 */
    public function discard(PDO $pdo): void
    {
        $this->discarded++;
        if ($this->idle === null) {
            return;
        }
        $this->total = max(0, $this->total - 1);
        $pdo = null;
    }

    /** @return array<string, int|float> */
    public function stats(): array
    {
        return [
            'server' => $this->serverId,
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

    private function ensureChannel(): void
    {
        if ($this->idle !== null) {
            return;
        }
        $this->idle = new Channel($this->max);
        // 预建 min 条，避免冷启动首批请求串行建连
        for ($i = 0; $i < $this->min; $i++) {
            $this->idle->push(ConnectionFactory::make($this->serverId));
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
