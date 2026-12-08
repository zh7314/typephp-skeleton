<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Snowflake;

use TypePhpSkeleton\Config\Repository;

/**
 * Snowflake ID：41 位毫秒时间戳 + 10 位 worker + 12 位序列。
 *
 * 单进程内单调递增；跨进程靠 worker 位区分。`fromConfig()` 会把配置的
 * workerId 与 hostname/pid 哈希后落到 0..1023，避免多容器、多 worker 撞号。
 * 时钟回拨时不后退、不抛异常，复用上一次时间戳继续发号（宁可短暂重复毫秒，
 * 也不让业务写失败）；序列用尽则忙等下一毫秒。
 */
final class Snowflake
{
    private const WORKER_BITS = 10;
    private const SEQUENCE_BITS = 12;
    private const MAX_WORKER = 1023;
    private const MAX_SEQUENCE = 4095;

    private int $lastMs = 0;

    private int $sequence = 0;

    public function __construct(
        private readonly int $epochMs,
        private readonly int $workerId,
    ) {
        if ($workerId < 0 || $workerId > self::MAX_WORKER) {
            throw new \InvalidArgumentException('workerId must be in [0, 1023], got ' . $workerId);
        }
    }

    public static function fromConfig(): Snowflake
    {
        return new Snowflake(
            (int) Repository::get('snowflake.epoch_ms', 1704067200000),
            self::processWorkerId((int) Repository::get('snowflake.worker_id', 0)),
        );
    }

    /**
     * 进程级 worker 位：配置值 + hostname/pid 哈希，保证同机多进程、多容器不撞号。
     */
    public static function processWorkerId(int $base): int
    {
        $host = gethostname();
        $seed = ($host === false ? 'unknown' : $host) . ':' . getmypid();

        return ($base + crc32($seed)) & self::MAX_WORKER;
    }

    public function next(): int
    {
        $now = self::nowMs();
        if ($now < $this->lastMs) {
            // 时钟回拨：复用上次时间戳，保证 ID 不重复
            $now = $this->lastMs;
        }

        if ($now === $this->lastMs) {
            $this->sequence = ($this->sequence + 1) & self::MAX_SEQUENCE;
            if ($this->sequence === 0) {
                $now = $this->waitNextMs();
            }
        } else {
            $this->sequence = 0;
        }

        $this->lastMs = $now;

        return (($now - $this->epochMs) << (self::SEQUENCE_BITS + self::WORKER_BITS))
            | ($this->workerId << self::SEQUENCE_BITS)
            | $this->sequence;
    }

    /**
     * 反解 ID（排查/测试用）。
     *
     * @return array{timestamp_ms: int, worker_id: int, sequence: int}
     */
    public function parse(int $id): array
    {
        return [
            'timestamp_ms' => ($id >> (self::SEQUENCE_BITS + self::WORKER_BITS)) + $this->epochMs,
            'worker_id' => ($id >> self::SEQUENCE_BITS) & self::MAX_WORKER,
            'sequence' => $id & self::MAX_SEQUENCE,
        ];
    }

    private function waitNextMs(): int
    {
        $now = self::nowMs();
        while ($now <= $this->lastMs) {
            usleep(200);
            $now = self::nowMs();
        }

        return $now;
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000.0);
    }
}
