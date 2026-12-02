<?php

declare(strict_types=1);

namespace App\Service\Cms;

use InvalidArgumentException;
use TypePhpSkeleton\Database\DB;

/**
 * 后台监控（Z6）：`overview` / `tableStatus` / `slowList` / `cleanSlow`。
 *
 * 数据来源只有两处：进程自身（php/swoole/内存/负载）和 MySQL
 * （`information_schema.TABLES` 看表体积、`request_log` 看慢请求）。
 * 不引入额外的监控组件——后台只要「够用的可观测性」，不是 APM。
 *
 * 慢请求的定义：`request_log.return_at - create_at` 毫秒差 ≥ 阈值（默认 500ms）。
 * `request_log` 没有耗时列，只能在 SQL 里现算；这也是为什么这里用固定 SQL 而不是 Builder
 * （Builder 明确不提供 `whereRaw`）。
 */
final class MonitorService
{
    /** 慢请求默认阈值（毫秒） */
    public const SLOW_MS = 500;

    /** 清理时至少要保留的阈值下限，防止把「全部日志」一把清掉 */
    public const MIN_SLOW_MS = 100;

    /** @return array<string, mixed> */
    public static function overview(): array
    {
        $tables = self::tableStatus();

        $totalRows = 0;
        foreach ($tables['list'] as $table) {
            $totalRows += (int) ($table['rows'] ?? 0);
        }

        return [
            'server_time' => date('Y-m-d H:i:s'),
            'php_version' => PHP_VERSION,
            'swoole_version' => defined('SWOOLE_VERSION') ? (string) SWOOLE_VERSION : '',
            'os' => PHP_OS_FAMILY,
            'pid' => (int) getmypid(),
            'memory_usage' => self::mb(memory_get_usage(true)),
            'memory_peak' => self::mb(memory_get_peak_usage(true)),
            'uptime_seconds' => self::uptimeSeconds(),
            'load_average' => self::loadAverage(),
            'table_count' => $tables['count'],
            'table_rows' => $totalRows,
        ];
    }

    /** @return array{count: int, list: list<array<string, mixed>>} */
    public static function tableStatus(): array
    {
        $rows = DB::select(
            'SELECT TABLE_NAME AS `table`, TABLE_ROWS AS `rows`, DATA_LENGTH AS `data_length`, '
            . 'INDEX_LENGTH AS `index_length`, ENGINE AS `engine`, TABLE_COLLATION AS `collation` '
            . 'FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            ['typephp_cms']
        );

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'table' => (string) ($row['table'] ?? ''),
                'rows' => (int) ($row['rows'] ?? 0),
                'data_length' => (int) ($row['data_length'] ?? 0),
                'index_length' => (int) ($row['index_length'] ?? 0),
                'engine' => (string) ($row['engine'] ?? ''),
                'collation' => (string) ($row['collation'] ?? ''),
            ];
        }

        return ['count' => count($list), 'list' => $list];
    }

    /**
     * @return array{count: int, list: list<array<string, mixed>>, min_ms: int}
     */
    public static function slowList(int $page = 1, int $pageSize = 20, int $minMs = self::SLOW_MS): array
    {
        if ($page < 1) {
            $page = 1;
        }
        if ($pageSize < 1 || $pageSize > 200) {
            $pageSize = 20;
        }
        $minMs = max(self::MIN_SLOW_MS, $minMs);

        $where = 'FROM typephp_cms.request_log WHERE return_at IS NOT NULL '
            . 'AND TIMESTAMPDIFF(MICROSECOND, create_at, return_at) >= ?';

        $countRows = DB::select('SELECT COUNT(*) AS `aggregate` ' . $where, [$minMs * 1000]);
        $total = (int) ($countRows[0]['aggregate'] ?? 0);

        // LIMIT/OFFSET 必须内联整数（PDO 原生预处理下绑定字符串会报错），已强转，不构成注入面
        $offset = ($page - 1) * $pageSize;
        $rows = DB::select(
            'SELECT id, method, ip, url, create_at, return_at, '
            . 'TIMESTAMPDIFF(MICROSECOND, create_at, return_at) DIV 1000 AS cost_ms '
            . $where . ' ORDER BY cost_ms DESC, id DESC LIMIT ' . $pageSize . ' OFFSET ' . $offset,
            [$minMs * 1000]
        );

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => (int) ($row['id'] ?? 0),
                'method' => (string) ($row['method'] ?? ''),
                'ip' => (string) ($row['ip'] ?? ''),
                'url' => (string) ($row['url'] ?? ''),
                'create_at' => (string) ($row['create_at'] ?? ''),
                'return_at' => (string) ($row['return_at'] ?? ''),
                'cost_ms' => (int) ($row['cost_ms'] ?? 0),
            ];
        }

        return ['count' => $total, 'list' => $list, 'min_ms' => $minMs];
    }

    /**
     * 清理「慢且旧」的请求日志；返回删除行数。
     *
     * 两个保底：阈值不低于 100ms、只删 `days` 天之前的记录。
     * 不带这两个条件就相当于「一键清空请求日志」，前端一次误点就没了。
     */
    public static function cleanSlow(int $minMs = self::SLOW_MS, int $days = 7): int
    {
        if ($minMs < self::MIN_SLOW_MS) {
            throw new InvalidArgumentException('清理阈值不能低于 ' . self::MIN_SLOW_MS . 'ms');
        }
        if ($days < 1) {
            throw new InvalidArgumentException('只允许清理 1 天以前的记录');
        }

        return DB::execute(
            'DELETE FROM typephp_cms.request_log WHERE return_at IS NOT NULL '
            . 'AND TIMESTAMPDIFF(MICROSECOND, create_at, return_at) >= ? '
            . 'AND create_at < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)',
            [$minMs * 1000]
        );
    }

    // ---------------------------------------------------------------- 内部

    private static function mb(int $bytes): string
    {
        return round($bytes / 1048576, 2) . 'MB';
    }

    /** 容器里读 /proc/uptime；开发机（Windows）没有这个文件，回 0 */
    private static function uptimeSeconds(): int
    {
        if (!file_exists('/proc/uptime')) {
            return 0;
        }
        $raw = @file_get_contents('/proc/uptime');
        if (!is_string($raw) || $raw === '') {
            return 0;
        }
        $parts = explode(' ', $raw);

        return (int) ($parts[0] ?? 0);
    }

    /** @return list<float> */
    private static function loadAverage(): array
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;

        return is_array($load) ? array_values($load) : [0.0, 0.0, 0.0];
    }
}
