<?php

declare(strict_types=1);

namespace App\Service\Cms;

use InvalidArgumentException;
use Throwable;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Database\DB;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Route\RouteCollector;

/**
 * 后台监控（Z6）：`overview` / `tableStatus` / `slowList` / `cleanSlow`。
 *
 * 出参形状以**真实 admin_ui 前端**为准（`src/views/system/monitor/index.vue`）：
 * - `overview` 是嵌套结构（app/mysql/redis/disk/business/slow），不是扁平字段；
 * - `tableStatus` 直接把 `data` 交给 el-table，必须是**裸数组**；
 * - `slowList` 走 scTable 组件，需要 `{count,list}`，行内字段对齐表格列；
 * - `cleanSlow` 前端读 `data.deleted`。
 *
 * 数据来源只有进程自身、MySQL（`SHOW GLOBAL STATUS/VARIABLES`、`information_schema`）、
 * Redis（`INFO`）与文件系统。任何一路异常都只降级为默认值，页面必须能继续渲染。
 */
final class MonitorService
{
    /** 慢请求默认阈值（毫秒） */
    public const SLOW_MS = 500;

    /** 清理时至少要保留的阈值下限，防止把「全部日志」一把清掉 */
    public const MIN_SLOW_MS = 100;

    /** CMS 库名（连接 DSN 不带 dbname，见 Config\Database::DEFAULT_DATABASE 注释） */
    private const DATABASE = 'typephp_cms';

    /** 数据表容量面板默认取前 N 张 */
    private const TOP_TABLES = 12;

    /**
     * overview 结果缓存时长（秒）。
     *
     * 前端 30s 自动刷新一次，而一次 overview 要跑 `SHOW GLOBAL STATUS` / `SHOW VARIABLES`
     * （各几百行）+ 11 个业务计数子查询 + 3 条 request_log 聚合。缓存 15s 后
     * 「每 30s 全算一遍」变成「每 30s 最多算一遍」，也不会让页面看起来不实时。
     */
    private const OVERVIEW_TTL = 15.0;

    /** @var array{at: float, data: array<string, mixed>}|null */
    private static ?array $overviewCache = null;

    /** @return array<string, mixed> */
    public static function overview(bool $force = false): array
    {
        $now = microtime(true);
        if (!$force && self::$overviewCache !== null && ($now - self::$overviewCache['at']) < self::OVERVIEW_TTL) {
            return self::$overviewCache['data'];
        }

        $data = [
            'checked_at' => date('Y-m-d H:i:s'),
            'app' => self::appInfo(),
            'mysql' => self::mysqlInfo(),
            'redis' => self::redisInfo(),
            'disk' => self::diskInfo(),
            'business' => self::businessInfo(),
            'slow' => self::slowInfo(),
        ];
        self::$overviewCache = ['at' => $now, 'data' => $data];

        return $data;
    }

    /**
     * 数据表容量 TOP N：前端 `this.tables = t.data`，所以返回**裸数组**。
     *
     * @return list<array<string, mixed>>
     */
    public static function tableStatus(int $limit = self::TOP_TABLES): array
    {
        if ($limit < 1 || $limit > 200) {
            $limit = self::TOP_TABLES;
        }

        $rows = DB::select(
            'SELECT TABLE_NAME AS table_name, TABLE_ROWS AS table_rows, '
            . 'DATA_LENGTH AS data_length, INDEX_LENGTH AS index_length, '
            . 'ENGINE AS engine, TABLE_COLLATION AS collation '
            . 'FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? '
            . 'ORDER BY DATA_LENGTH + INDEX_LENGTH DESC, TABLE_NAME LIMIT ' . $limit,
            [self::DATABASE]
        );

        $list = [];
        foreach ($rows as $row) {
            $dataLength = (int) ($row['data_length'] ?? 0);
            $indexLength = (int) ($row['index_length'] ?? 0);
            $list[] = [
                'table_name' => (string) ($row['table_name'] ?? ''),
                'table_rows' => (int) ($row['table_rows'] ?? 0),
                'data_length' => $dataLength,
                'index_length' => $indexLength,
                'size_text' => self::formatBytes($dataLength + $indexLength),
                'engine' => (string) ($row['engine'] ?? ''),
                'collation' => (string) ($row['collation'] ?? ''),
            ];
        }

        return $list;
    }

    /**
     * 慢请求明细：`{count,list}` 供 scTable 消费。
     *
     * 筛选条件全部可选（与前端搜索栏一致）；`min_ms` 不传时不过滤，
     * 由 `level` 字段区分「正常/偏慢/慢」。
     *
     * @param array<string, mixed> $where keyword/method/min_ms/start_time/end_time
     * @return array{count: int, list: list<array<string, mixed>>}
     */
    public static function slowList(array $where = [], int $page = 0, int $pageSize = 0): array
    {
        // 用落库的 duration_ms（ApiLogMiddleware 在写 return_at 时一并算好）。
        // 原来这里是 TIMESTAMPDIFF(...)，函数列走不了索引，2 万行的 request_log 每次全表扫。
        $sql = 'FROM ' . self::DATABASE . '.request_log WHERE return_at IS NOT NULL AND duration_ms IS NOT NULL';
        $bindings = [];

        $keyword = trim((string) ($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $sql .= ' AND url LIKE ?';
            $bindings[] = '%' . $keyword . '%';
        }

        $method = strtoupper(trim((string) ($where['method'] ?? '')));
        if ($method !== '') {
            $sql .= ' AND method = ?';
            $bindings[] = $method;
        }

        $startTime = trim((string) ($where['start_time'] ?? ''));
        if ($startTime !== '') {
            $sql .= ' AND create_at >= ?';
            $bindings[] = $startTime;
        }

        $endTime = trim((string) ($where['end_time'] ?? ''));
        if ($endTime !== '') {
            $sql .= ' AND create_at <= ?';
            $bindings[] = $endTime;
        }

        $minMs = (int) ($where['min_ms'] ?? 0);
        if ($minMs > 0) {
            $sql .= ' AND duration_ms >= ?';
            $bindings[] = $minMs;
        }

        $countRows = DB::select('SELECT COUNT(*) AS `aggregate` ' . $sql, $bindings);
        $total = (int) ($countRows[0]['aggregate'] ?? 0);

        $select = 'SELECT id, create_at, return_at, method, url, ip, '
            . 'duration_ms, '
            . 'SUBSTRING_INDEX(url, CHAR(63), 1) AS path ' . $sql . ' ORDER BY id DESC';

        if ($page > 0 && $pageSize > 0) {
            // LIMIT/OFFSET 内联整数（PDO 原生预处理下绑定字符串会报错），已强转，不构成注入面
            $offset = ($page - 1) * $pageSize;
            $select .= ' LIMIT ' . $pageSize . ' OFFSET ' . $offset;
        }

        $list = [];
        foreach (DB::select($select, $bindings) as $row) {
            $duration = (int) ($row['duration_ms'] ?? 0);
            $list[] = [
                'id' => (int) ($row['id'] ?? 0),
                'create_at' => (string) ($row['create_at'] ?? ''),
                'return_at' => (string) ($row['return_at'] ?? ''),
                'method' => (string) ($row['method'] ?? ''),
                'url' => (string) ($row['url'] ?? ''),
                'path' => (string) ($row['path'] ?? ''),
                'ip' => (string) ($row['ip'] ?? ''),
                'duration_ms' => $duration,
                'level' => self::level($duration),
            ];
        }

        return ['count' => $total, 'list' => $list];
    }

    /**
     * 清理「慢且旧」的请求日志；返回删除行数。
     *
     * 两个保底：阈值不低于 100ms、只删 `days` 天之前的记录。
     * 不带这两个条件就相当于「一键清空请求日志」，前端一次误点就没了。
     */
    public static function cleanSlow(int $days = 7, int $minMs = self::SLOW_MS): int
    {
        if ($minMs < self::MIN_SLOW_MS) {
            throw new InvalidArgumentException('清理阈值不能低于 ' . self::MIN_SLOW_MS . 'ms');
        }
        if ($days < 1) {
            throw new InvalidArgumentException('只允许清理 1 天以前的记录');
        }

        return DB::execute(
            'DELETE FROM ' . self::DATABASE . '.request_log WHERE return_at IS NOT NULL '
            . 'AND duration_ms IS NOT NULL AND duration_ms >= ? '
            . 'AND create_at < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)',
            [$minMs]
        );
    }

    // ---------------------------------------------------------------- 应用

    /** @return array<string, mixed> */
    private static function appInfo(): array
    {
        $opcache = false;
        if (function_exists('opcache_get_status')) {
            $status = @opcache_get_status(false);
            $opcache = is_array($status) && !empty($status['opcache_enabled']);
        }

        $debug = (bool) Repository::get('app.debug', false);

        return [
            'php_version' => PHP_VERSION,
            'framework_version' => self::frameworkVersion(),
            'env' => $debug ? 'local' : 'production',
            'sapi' => PHP_SAPI,
            'debug' => $debug,
            'opcache' => $opcache,
            'route_total' => self::routeTotal(),
            'memory_usage' => self::formatBytes(memory_get_usage(true)),
            'cache_store' => (string) Repository::get('cache.store', 'file'),
            'uptime_text' => self::systemUptimeText(),
        ];
    }

    private static function frameworkVersion(): string
    {
        try {
            return (string) \Config\App::VERSION;
        } catch (Throwable) {
            return '-';
        }
    }

    /** 路由总数：重建一次收集器计数，避免在进程里再存一份全局状态 */
    private static function routeTotal(): int
    {
        try {
            $collector = new RouteCollector();
            \Config\Route::routes($collector);

            return count($collector->getRoutes());
        } catch (Throwable) {
            return 0;
        }
    }

    // ---------------------------------------------------------------- MySQL

    /** @return array<string, mixed> */
    private static function mysqlInfo(): array
    {
        $data = [
            'version' => '-',
            'database' => self::DATABASE,
            'uptime_text' => '-',
            'threads_connected' => 0,
            'threads_running' => 0,
            'max_used_connections' => 0,
            'slow_queries' => 0,
            'slow_query_log' => false,
            'long_query_time' => 0,
            'buffer_pool_size' => '-',
            'buffer_hit_rate' => null,
            'qps' => 0,
            'data_size' => '-',
            'tables' => 0,
        ];

        try {
            $status = self::keyValue(DB::select('SHOW GLOBAL STATUS'));
            $variables = self::keyValue(DB::select('SHOW VARIABLES'));
            $versionRows = DB::select('SELECT VERSION() AS `version`');
            $sizeRows = DB::select(
                'SELECT SUM(DATA_LENGTH + INDEX_LENGTH) AS `size`, COUNT(*) AS `cnt` '
                . 'FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?',
                [self::DATABASE]
            );

            $uptime = (int) ($status['Uptime'] ?? 0);
            $questions = (int) ($status['Questions'] ?? 0);
            $reads = (int) ($status['Innodb_buffer_pool_reads'] ?? 0);
            $readRequests = (int) ($status['Innodb_buffer_pool_read_requests'] ?? 0);

            $data['version'] = (string) ($versionRows[0]['version'] ?? '-');
            $data['uptime_text'] = $uptime > 0 ? self::formatDuration($uptime) : '-';
            $data['threads_connected'] = (int) ($status['Threads_connected'] ?? 0);
            $data['threads_running'] = (int) ($status['Threads_running'] ?? 0);
            $data['max_used_connections'] = (int) ($status['Max_used_connections'] ?? 0);
            $data['slow_queries'] = (int) ($status['Slow_queries'] ?? 0);
            $data['slow_query_log'] = strtoupper((string) ($variables['slow_query_log'] ?? 'OFF')) === 'ON';
            $data['long_query_time'] = (float) ($variables['long_query_time'] ?? 0);
            $data['buffer_pool_size'] = self::formatBytes((int) ($variables['innodb_buffer_pool_size'] ?? 0));
            $data['buffer_hit_rate'] = $readRequests > 0
                ? round((1 - $reads / $readRequests) * 100, 2)
                : null;
            $data['qps'] = $uptime > 0 ? round($questions / $uptime, 2) : 0;
            $data['data_size'] = self::formatBytes((int) ($sizeRows[0]['size'] ?? 0));
            $data['tables'] = (int) ($sizeRows[0]['cnt'] ?? 0);
        } catch (Throwable) {
            // 库连接异常时返回默认值，页面继续渲染
        }

        return $data;
    }

    // ---------------------------------------------------------------- Redis

    /** @return array<string, mixed> */
    private static function redisInfo(): array
    {
        $data = [
            'ok' => false,
            'version' => null,
            'used_memory' => null,
            'used_memory_peak' => null,
            'connected_clients' => 0,
            'keys' => 0,
            'hit_rate' => null,
            'uptime_text' => '-',
        ];

        try {
            $info = self::parseRedisInfo(Redis::command('info'));

            $hits = (int) ($info['keyspace_hits'] ?? 0);
            $misses = (int) ($info['keyspace_misses'] ?? 0);
            $uptime = (int) ($info['uptime_in_seconds'] ?? 0);

            $data['ok'] = true;
            $data['version'] = $info['redis_version'] ?? null;
            $data['used_memory'] = $info['used_memory_human'] ?? null;
            $data['used_memory_peak'] = $info['used_memory_peak_human'] ?? null;
            $data['connected_clients'] = (int) ($info['connected_clients'] ?? 0);
            $data['hit_rate'] = ($hits + $misses) > 0
                ? round($hits / ($hits + $misses) * 100, 2)
                : null;
            $data['uptime_text'] = $uptime > 0 ? self::formatDuration($uptime) : '-';
            $data['keys'] = (int) Redis::command('dbsize');
        } catch (Throwable) {
            // Redis 未启用或不可用：页面显示「不可用」即可
        }

        return $data;
    }

    /**
     * `INFO` 在自研 RESP 客户端里是 bulk string（"# Server\r\nkey:value\r\n..."）。
     *
     * @return array<string, string>
     */
    private static function parseRedisInfo(mixed $raw): array
    {
        if (is_array($raw)) {
            $flat = [];
            foreach ($raw as $key => $value) {
                if (is_array($value)) {
                    foreach ($value as $innerKey => $innerValue) {
                        $flat[(string) $innerKey] = (string) $innerValue;
                    }
                } else {
                    $flat[(string) $key] = (string) $value;
                }
            }

            return $flat;
        }

        $flat = [];
        foreach (preg_split('/\r?\n/', (string) $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $flat[substr($line, 0, $pos)] = substr($line, $pos + 1);
        }

        return $flat;
    }

    // ---------------------------------------------------------------- 磁盘

    /** @return array<string, mixed> */
    private static function diskInfo(): array
    {
        $base = getcwd();
        if (!is_string($base) || $base === '') {
            $base = '/workspace';
        }

        $total = @disk_total_space($base);
        $free = @disk_free_space($base);
        $total = $total === false ? 0.0 : (float) $total;
        $free = $free === false ? 0.0 : (float) $free;
        $used = max($total - $free, 0.0);

        $backupDir = $base . '/runtime/backup';
        $backup = self::dirStat($backupDir);
        $log = self::dirStat($base . '/runtime/logs');

        return [
            'total' => self::formatBytes($total),
            'used' => self::formatBytes($used),
            'free' => self::formatBytes($free),
            'used_percent' => $total > 0 ? round($used / $total * 100, 1) : 0,
            'backup_files' => $backup['files'],
            'backup_size' => self::formatBytes($backup['size']),
            'backup_dir' => $backupDir,
            'log_size' => self::formatBytes($log['size']),
        ];
    }

    /** @return array{files: int, size: int} */
    private static function dirStat(string $dir): array
    {
        $files = 0;
        $size = 0;
        if (is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (!is_file($file)) {
                    continue;
                }
                $files++;
                $size += (int) @filesize($file);
            }
        }

        return ['files' => $files, 'size' => $size];
    }

    // ---------------------------------------------------------------- 业务

    /** @return array<string, mixed> */
    private static function businessInfo(): array
    {
        $data = [
            'news_today' => 0,
            'news_total' => 0,
            'product_total' => 0,
            'download_total' => 0,
            'video_total' => 0,
            'lang_total' => 0,
            'message_today' => 0,
            'message_pending' => 0,
            'message_total' => 0,
            'feedback_today' => 0,
            'feedback_total' => 0,
        ];

        // 一次往返拿全部计数：监控页每 30s 自动刷新，不值得发 11 条查询
        $rows = DB::select(
            'SELECT '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.news) AS news_total, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.news WHERE create_at >= CURDATE()) AS news_today, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.product) AS product_total, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.download) AS download_total, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.video) AS video_total, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.lang) AS lang_total, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.message) AS message_total, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.message WHERE create_at >= CURDATE()) AS message_today, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.message WHERE status = 10) AS message_pending, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.feedback) AS feedback_total, '
            . '(SELECT COUNT(*) FROM ' . self::DATABASE . '.feedback WHERE create_at >= CURDATE()) AS feedback_today'
        );

        foreach (array_keys($data) as $key) {
            $data[$key] = (int) ($rows[0][$key] ?? 0);
        }

        // 首页 dashboard 的「近 14 天内容发布」读的是 business.content_trend（[{day,news,message}]）
        $data['content_trend'] = self::contentTrend(14);

        return $data;
    }

    /**
     * 近 N 天每天的新增新闻/留言数（含 0 值补齐，前端直接 map 成 x 轴）。
     *
     * @return list<array{day: string, news: int, message: int}>
     */
    private static function contentTrend(int $days = 14): array
    {
        $days = max(1, min(60, $days));
        $start = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $db = self::DATABASE;

        $news = [];
        $messages = [];
        try {
            $rows = DB::select(
                'SELECT `src`, `day`, COUNT(*) AS `total` FROM ('
                . 'SELECT ? AS `src`, DATE(create_at) AS `day` FROM ' . $db . '.news WHERE create_at >= ? '
                . 'UNION ALL '
                . 'SELECT ? AS `src`, DATE(create_at) AS `day` FROM ' . $db . '.message WHERE create_at >= ?'
                . ') AS `t` GROUP BY `src`, `day`',
                ['news', $start, 'message', $start]
            );
            foreach ($rows as $row) {
                $day = (string) ($row['day'] ?? '');
                if ((string) ($row['src'] ?? '') === 'news') {
                    $news[$day] = (int) ($row['total'] ?? 0);
                } else {
                    $messages[$day] = (int) ($row['total'] ?? 0);
                }
            }
        } catch (Throwable) {
            // 单表缺失不影响首页其它区块
        }

        $trend = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime('-' . $i . ' days'));
            $trend[] = [
                'day' => $day,
                'news' => $news[$day] ?? 0,
                'message' => $messages[$day] ?? 0,
            ];
        }

        return $trend;
    }

    // ---------------------------------------------------------------- 慢请求

    /** @return array<string, mixed> */
    private static function slowInfo(): array
    {
        $threshold = self::SLOW_MS;
        $since = date('Y-m-d H:i:s', time() - 86400);
        $base = 'FROM ' . self::DATABASE . '.request_log WHERE return_at IS NOT NULL '
            . 'AND duration_ms IS NOT NULL AND create_at >= ?';

        $count = 0;
        $maxMs = 0;
        $topPaths = [];

        try {
            $countRows = DB::select(
                'SELECT COUNT(*) AS `aggregate` ' . $base . ' AND duration_ms >= ?',
                [$since, $threshold]
            );
            $count = (int) ($countRows[0]['aggregate'] ?? 0);

            $maxRows = DB::select('SELECT MAX(duration_ms) AS `max_ms` ' . $base, [$since]);
            $maxMs = (int) ($maxRows[0]['max_ms'] ?? 0);

            $pathRows = DB::select(
                'SELECT SUBSTRING_INDEX(url, CHAR(63), 1) AS `path`, COUNT(*) AS `times`, '
                . 'ROUND(AVG(duration_ms)) AS `avg_ms`, '
                . 'MAX(duration_ms) AS `max_ms` '
                . $base . ' AND duration_ms >= ? GROUP BY `path` ORDER BY `times` DESC LIMIT 8',
                [$since, $threshold]
            );
            foreach ($pathRows as $row) {
                $topPaths[] = [
                    'path' => (string) ($row['path'] ?? ''),
                    'times' => (int) ($row['times'] ?? 0),
                    'avg_ms' => (int) ($row['avg_ms'] ?? 0),
                    'max_ms' => (int) ($row['max_ms'] ?? 0),
                ];
            }
        } catch (Throwable) {
            // 日志表异常时返回空数据
        }

        return [
            'threshold_ms' => $threshold,
            'count_24h' => $count,
            'max_ms' => $maxMs,
            'top_paths' => $topPaths,
        ];
    }

    private static function level(int $durationMs): string
    {
        if ($durationMs >= self::SLOW_MS * 2) {
            return '慢';
        }

        return $durationMs >= self::SLOW_MS ? '偏慢' : '正常';
    }

    // ---------------------------------------------------------------- 工具

    /**
     * `SHOW GLOBAL STATUS/VARIABLES` 两列：Variable_name / Value。
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, string>
     */
    private static function keyValue(array $rows): array
    {
        $data = [];
        foreach ($rows as $row) {
            $name = (string) ($row['Variable_name'] ?? $row['variable_name'] ?? '');
            if ($name === '') {
                continue;
            }
            $data[$name] = (string) ($row['Value'] ?? $row['value'] ?? '');
        }

        return $data;
    }

    /** 容器里读 /proc/uptime；开发机（Windows）没有这个文件，回 '-' */
    private static function systemUptimeText(): string
    {
        if (is_readable('/proc/uptime')) {
            $content = @file_get_contents('/proc/uptime');
            if (is_string($content)) {
                $seconds = (int) (explode(' ', trim($content))[0] ?? 0);
                if ($seconds > 0) {
                    return self::formatDuration($seconds);
                }
            }
        }

        return '-';
    }

    private static function formatDuration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($days > 0) {
            return $days . ' 天 ' . $hours . ' 小时';
        }
        if ($hours > 0) {
            return $hours . ' 小时 ' . $minutes . ' 分钟';
        }

        return $minutes . ' 分钟';
    }

    private static function formatBytes(float|int $bytes): string
    {
        $bytes = (float) $bytes;
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);
        $value = $bytes / (1024 ** $power);

        return round($value, $power === 0 ? 0 : 1) . ' ' . $units[$power];
    }
}
