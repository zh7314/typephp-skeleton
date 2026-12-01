<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\LoggerInterface;

/**
 * SQL 执行日志 / 慢查询（B2）。
 *
 * 设计约束：**本包不依赖 log 包的具体类**，只认 contracts 的 `LoggerInterface`；
 * 谁来写、写到哪、什么格式，由组合根（kernel）注入决定。
 *
 * 为什么不用 `error_log` 或直接写文件：A5/A6 的教训——每请求一次同步写盘能把吞吐砍半，
 * 所以这里只负责「判断要不要记」，真正的缓冲与落盘交给 log 包的 handler。
 */
final class QueryLogger
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly int $slowMs = 100,
        private readonly bool $logAll = false,
        private readonly int $maxSqlLength = 500,
    ) {
    }

    /** 从 `database.slow_query_ms` / `database.log_queries` 装配（含环境变量覆盖） */
    public static function fromConfig(LoggerInterface $logger): self
    {
        return new self(
            $logger,
            (int) Repository::get('database.slow_query_ms', 100),
            (bool) Repository::get('database.log_queries', false),
        );
    }

    public function slowThreshold(): int
    {
        return $this->slowMs;
    }

    /**
     * @param array<string|int, mixed> $bindings
     */
    public function measure(string $sql, array $bindings, float $ms): void
    {
        if ($ms >= (float) $this->slowMs) {
            $this->logger->warning('slow sql {ms}ms: {sql}', [
                'ms' => round($ms, 2),
                'sql' => $this->normalize($sql),
                'bindings' => $this->mask($bindings),
                'threshold_ms' => $this->slowMs,
            ]);

            return;
        }

        if ($this->logAll) {
            $this->logger->debug('sql {ms}ms: {sql}', [
                'ms' => round($ms, 2),
                'sql' => $this->normalize($sql),
                'bindings' => $this->mask($bindings),
            ]);
        }
    }

    /** 压成一行并截断：SQL 里的换行/缩进会把日志切成多行，采集侧很难按行解析 */
    public function normalize(string $sql): string
    {
        $flat = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
        if (strlen($flat) <= $this->maxSqlLength) {
            return $flat;
        }

        // 必须按字符截断：按字节切会把多字节字符劈成半个，JSON 格式化器（json_encode）会直接抛错
        return mb_substr($flat, 0, $this->maxSqlLength) . '…';
    }

    /**
     * 敏感参数打码：密码/令牌类键一律 `***`，其余保留原值（排查要看得见条件值）。
     *
     * @param array<string|int, mixed> $bindings
     * @return array<string|int, mixed>
     */
    public function mask(array $bindings): array
    {
        $masked = [];
        foreach ($bindings as $key => $value) {
            if (is_string($key) && preg_match('/(pass|secret|token|key|credential)/i', $key) === 1) {
                $masked[$key] = '***';
                continue;
            }
            $masked[$key] = is_scalar($value) || $value === null ? $value : gettype($value);
        }

        return $masked;
    }
}
