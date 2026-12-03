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
 * 生命周期（`database.pool_probe_seconds` / `pool_max_idle_seconds`）：
 * - **借出前探活**：空闲超过 probe 阈值的连接先 `SELECT 1`，死了就地换新（这是「全表全对」的关键，
 *   见 `Config\Database::POOL_PROBE_SECONDS` 的注释）；
 * - **定时收缩**：`sweep()` 关掉空闲超过 max_idle 的连接，把池压回 `min`；由 kernel 挂在
 *   `TimerService` 上（30s 一次），没有额外协程，停机时随 timers 一起停。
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

    /** 探活命中次数 / 探活发现的死连接次数 */
    private int $probed = 0;
    private int $replaced = 0;

    /** @var array<int, float> spl_object_id(PDO) => 归还时刻；用于判断空闲时长 */
    private array $lastUsed = [];

    private function __construct(
        private readonly int $serverId,
        private readonly int $min,
        private readonly int $max,
        private readonly float $timeoutSeconds,
        private readonly float $probeSeconds = 30.0,
        private readonly float $maxIdleSeconds = 120.0,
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
            (float) Repository::get('database.pool_probe_seconds', 30),
            (float) Repository::get('database.pool_max_idle_seconds', 120),
        );
        self::$pools[$serverId] = $pool;
        return $pool;
    }

    /**
     * 定时收缩所有已建池（kernel 的维护定时器调用）。
     *
     * 只扫已经实例化的池：没人用过的 server 不该被这条定时器唤醒建连。
     *
     * @return int 本次关掉的连接数
     */
    public static function sweepAll(): int
    {
        $closed = 0;
        foreach (self::$pools as $pool) {
            $closed += $pool->sweep();
        }
        return $closed;
    }

    /** 仅测试用：丢弃进程内所有池（配置或环境变了要重建） */
    public static function reset(): void
    {
        self::$pools = [];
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
            return $this->reuse($pdo);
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
            return $this->reuse($pdo);
        }

        throw new PoolTimeoutException(sprintf(
            'connection pool timeout: server=%d, max=%d, waited=%.1fs',
            $this->serverId,
            $this->max,
            $this->timeoutSeconds
        ));
    }

    /**
     * 复用一条空闲连接：明显空闲过的先验活，死了就**在原地换一条新的**。
     *
     * 为什么是「就地换」而不是「丢弃后让调用方重试」：这里还没把连接交给业务，
     * 换新的对调用方完全透明，一次失败不会变成 500。`total` 保持占用（槽位没释放）。
     */
    private function reuse(PDO $pdo): PDO
    {
        $id = spl_object_id($pdo);
        $last = $this->lastUsed[$id] ?? 0.0;
        unset($this->lastUsed[$id]);

        // 刚放回来（毫秒级）的连接不探活，否则等于每条 SQL 多一次 RTT
        if ($last > 0.0 && microtime(true) - $last <= $this->probeSeconds) {
            return $pdo;
        }

        $this->probed++;
        if ($this->probe($pdo)) {
            return $pdo;
        }

        // 服务端已单方面断开（wait_timeout / 重启 / 代理掐链）：这条连接不可救，换新的
        $this->replaced++;
        $this->discarded++;
        $this->created++;
        $pdo = null;

        return ConnectionFactory::make($this->serverId);
    }

    /** 一条连接是否还能用。`SELECT 1` 走的是同一条 TCP，能真实验证服务端状态 */
    private function probe(PDO $pdo): bool
    {
        try {
            $statement = $pdo->query('SELECT 1');
            return $statement !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function put(PDO $pdo): void
    {
        if ($this->idle === null) {
            return; // 非池化连接：交给 GC
        }
        $this->lastUsed[spl_object_id($pdo)] = microtime(true);
        if (!$this->idle->push($pdo, 0.0001)) {
            // 空闲队列已满：收缩
            unset($this->lastUsed[spl_object_id($pdo)]);
            $this->total = max(0, $this->total - 1);
        }
    }

    /** 连接已损坏（SQL 异常）时丢弃，不归还，并释放占位 */
    public function discard(PDO $pdo): void
    {
        $this->discarded++;
        unset($this->lastUsed[spl_object_id($pdo)]);
        if ($this->idle === null) {
            return;
        }
        $this->total = max(0, $this->total - 1);
        $pdo = null;
    }

    /**
     * 关掉空闲超过 `maxIdleSeconds` 的连接，池不会低于 `min`。
     *
     * 做法：把空闲队列非阻塞地抽干 → 逐条判断 → 新鲜的再放回去。
     * 抽干期间 `total` 不变，别的协程最多在 `pop` 上等一个微秒级的时间窗（不建新连接、
     * 也不会误判池满），所以不需要额外锁。单次最多处理 `$limit` 条，避免长暂停。
     *
     * @return int 关掉的条数
     */
    public function sweep(int $limit = 8): int
    {
        if ($this->idle === null || $this->total <= $this->min) {
            return 0; // 没超过下界：没什么可收的，别做无意义的 pop/push
        }

        $now = microtime(true);
        $closed = 0;
        $keep = [];
        $checked = 0;

        while ($checked < $limit) {
            $pdo = $this->idle->pop(0.0001);
            if (!$pdo instanceof PDO) {
                break;
            }
            $checked++;
            $id = spl_object_id($pdo);
            $idleFor = $now - ($this->lastUsed[$id] ?? 0.0);

            if ($idleFor > $this->maxIdleSeconds && $this->total > $this->min) {
                unset($this->lastUsed[$id]);
                $this->total--;
                $closed++;
                $pdo = null; // 引用释放即关连接
                continue;
            }
            $keep[] = $pdo;
        }

        foreach ($keep as $pdo) {
            $this->idle->push($pdo, 0.0001);
        }

        return $closed;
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
            'probed' => $this->probed,
            'replaced' => $this->replaced,
            'probe_seconds' => $this->probeSeconds,
            'max_idle_seconds' => $this->maxIdleSeconds,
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
            $pdo = ConnectionFactory::make($this->serverId);
            $this->lastUsed[spl_object_id($pdo)] = microtime(true);
            $this->idle->push($pdo);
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
