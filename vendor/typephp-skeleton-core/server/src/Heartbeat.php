<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

/**
 * 心跳计时器（D2/D5 统一出口）：只回答一件事——「从最后一次活动到现在过了多久，该不该发心跳了」。
 *
 * 为什么值得单独成一个类（2026-12-02 收掉偏差 D）：
 * - WS 之前把 30 秒写死在 `recv()` 上，SSE 走的是另一套 `next($heartbeat)` 超时，
 *   两边语义相同却各写一遍，改参数时容易漏一处；
 * - 这里只做算术、可注入时钟，纯逻辑可单测，不碰任何 IO，AOT 下无副作用。
 *
 * 约定：收到任何数据、或已经发过一次心跳，都调 `touch()` 重新计时；
 * 空闲到 `intervalSeconds` 就由调用方发 ping（WS）或 `: ping` 注释行（SSE）。
 */
final class Heartbeat
{
    private float $lastActivity;

    public function __construct(
        private readonly float $intervalSeconds,
        ?float $now = null,
    ) {
        if ($intervalSeconds <= 0) {
            throw new \InvalidArgumentException('心跳间隔必须大于 0：' . $intervalSeconds);
        }
        $this->lastActivity = $now ?? microtime(true);
    }

    public function interval(): float
    {
        return $this->intervalSeconds;
    }

    /** 重置计时：收到帧 / 发出心跳 / 刚建立连接后调用 */
    public function touch(?float $now = null): void
    {
        $this->lastActivity = $now ?? microtime(true);
    }

    /** 距上次活动的秒数 */
    public function idleFor(?float $now = null): float
    {
        return ($now ?? microtime(true)) - $this->lastActivity;
    }

    /** 是否该发心跳（空闲满一个间隔） */
    public function due(?float $now = null): bool
    {
        return $this->idleFor($now) >= $this->intervalSeconds;
    }
}
