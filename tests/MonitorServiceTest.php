<?php

declare(strict_types=1);

namespace Tests;

use App\Service\Cms\MonitorService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * Z6：监控四个动作（连真库，不可达则 skip）。
 *
 * 出参形状以真实 admin_ui 为准：`overview` 必须是嵌套结构、`tableStatus` 必须是裸数组，
 * 否则前端监控页白屏（2026-12-03 实测 `Cannot read properties of undefined`）。
 *
 * 另外两条「防误操作」的保底仍需成立：慢请求阈值不得低于 100ms（否则等于清空日志）、
 * 清理只能针对 N 天前的记录。
 */
final class MonitorServiceTest extends TestCase
{
    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));
            $ok = $pdo->query("SHOW TABLES FROM typephp_cms LIKE 'request_log'")->fetchColumn() !== false;
            unset($pdo);
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (!$ok) {
            self::markTestSkipped('typephp_cms 未初始化（02_cms.sql 未执行）');
        }
    }

    public function testOverviewMatchesAdminUiNestedShape(): void
    {
        $overview = MonitorService::overview();

        foreach (['checked_at', 'app', 'mysql', 'redis', 'disk', 'business', 'slow'] as $key) {
            self::assertArrayHasKey($key, $overview, '缺少字段：' . $key);
        }

        foreach (['php_version', 'framework_version', 'env', 'sapi', 'debug', 'opcache', 'route_total', 'memory_usage', 'cache_store', 'uptime_text'] as $key) {
            self::assertArrayHasKey($key, $overview['app'], '缺少 app.' . $key);
        }

        foreach (['version', 'database', 'uptime_text', 'threads_connected', 'threads_running', 'max_used_connections', 'slow_queries', 'slow_query_log', 'long_query_time', 'buffer_pool_size', 'buffer_hit_rate', 'qps', 'data_size', 'tables'] as $key) {
            self::assertArrayHasKey($key, $overview['mysql'], '缺少 mysql.' . $key);
        }
        self::assertGreaterThanOrEqual(24, $overview['mysql']['tables']);

        foreach (['ok', 'version', 'used_memory', 'used_memory_peak', 'connected_clients', 'keys', 'hit_rate', 'uptime_text'] as $key) {
            self::assertArrayHasKey($key, $overview['redis'], '缺少 redis.' . $key);
        }

        foreach (['total', 'used', 'free', 'used_percent', 'backup_files', 'backup_size', 'backup_dir', 'log_size'] as $key) {
            self::assertArrayHasKey($key, $overview['disk'], '缺少 disk.' . $key);
        }

        foreach (['news_today', 'news_total', 'product_total', 'download_total', 'video_total', 'lang_total', 'message_today', 'message_pending', 'message_total', 'feedback_today', 'feedback_total'] as $key) {
            self::assertArrayHasKey($key, $overview['business'], '缺少 business.' . $key);
            self::assertIsInt($overview['business'][$key]);
        }
        self::assertGreaterThan(0, $overview['business']['news_total']);

        // 首页 dashboard「近 14 天内容发布」：长度固定、0 值补齐、字段齐全
        $trend = $overview['business']['content_trend'];
        self::assertIsArray($trend);
        self::assertCount(14, $trend);
        self::assertSame(date('Y-m-d'), $trend[13]['day'], '最后一天应是今天');
        foreach ($trend as $item) {
            self::assertArrayHasKey('day', $item);
            self::assertArrayHasKey('news', $item);
            self::assertArrayHasKey('message', $item);
        }

        self::assertSame(MonitorService::SLOW_MS, $overview['slow']['threshold_ms']);
        self::assertArrayHasKey('count_24h', $overview['slow']);
        self::assertArrayHasKey('max_ms', $overview['slow']);
        self::assertIsArray($overview['slow']['top_paths']);
    }

    public function testTableStatusReturnsBareList(): void
    {
        $status = MonitorService::tableStatus(5);

        self::assertCount(5, $status);
        self::assertArrayHasKey('table_name', $status[0]);
        self::assertArrayHasKey('size_text', $status[0]);

        $all = MonitorService::tableStatus(200);
        $names = array_column($all, 'table_name');
        self::assertContains('news', $names);
        self::assertContains('request_log', $names);

        // 用户偏好：库统一 utf8mb4_general_ci（兼容 5.7/8.0）
        foreach ($all as $table) {
            self::assertSame('utf8mb4_general_ci', $table['collation'], '表排序规则不一致：' . $table['table_name']);
        }
    }

    public function testSlowListMatchesScTableContract(): void
    {
        $result = MonitorService::slowList([], 1, 5);

        self::assertArrayHasKey('count', $result);
        self::assertCount(min(5, $result['count']), $result['list']);

        foreach (array_slice($result['list'], 0, 1) as $row) {
            foreach (['id', 'create_at', 'return_at', 'method', 'path', 'ip', 'duration_ms', 'level'] as $key) {
                self::assertArrayHasKey($key, $row, '缺少行字段：' . $key);
            }
        }
    }

    public function testSlowListFiltersByMinMs(): void
    {
        $result = MonitorService::slowList(['min_ms' => 300], 1, 50);

        self::assertIsArray($result['list']);
        if ($result['list'] === []) {
            self::assertSame(0, $result['count']);
        }
        foreach ($result['list'] as $row) {
            self::assertGreaterThanOrEqual(300, $row['duration_ms']);
        }
    }

    public function testSlowListFiltersByMethod(): void
    {
        $result = MonitorService::slowList(['method' => 'post'], 1, 5);

        self::assertIsArray($result['list']);
        if ($result['list'] === []) {
            self::assertSame(0, $result['count']);
        }
        foreach ($result['list'] as $row) {
            self::assertSame('POST', $row['method']);
        }
    }

    public function testCleanSlowRejectsDangerousThreshold(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MonitorService::cleanSlow(7, 10);
    }

    public function testCleanSlowRejectsZeroDays(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MonitorService::cleanSlow(0, 500);
    }

    public function testCleanSlowRunsWithSafeArguments(): void
    {
        // 只删 7 天前的慢请求，种子数据不会命中，返回 0 也不会报错
        self::assertIsInt(MonitorService::cleanSlow(7, 500));
    }
}
