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
 * 这里最重要的不是字段值，而是两条「防误操作」的保底：
 * 慢请求阈值不得低于 100ms（否则等于清空日志）、清理只能针对 N 天前的记录。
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

    public function testOverviewHasProcessFacts(): void
    {
        $overview = MonitorService::overview();

        foreach (['server_time', 'php_version', 'memory_usage', 'load_average', 'table_count', 'table_rows'] as $key) {
            self::assertArrayHasKey($key, $overview, '缺少字段：' . $key);
        }
        self::assertIsArray($overview['load_average']);
        self::assertGreaterThan(0, $overview['table_count']);
    }

    public function testTableStatusCoversCmsAndUsesGeneralCi(): void
    {
        $status = MonitorService::tableStatus();

        self::assertGreaterThanOrEqual(24, $status['count']);
        $names = [];
        foreach ($status['list'] as $table) {
            $names[] = $table['table'];
            // 用户偏好：库统一 utf8mb4_general_ci（兼容 5.7/8.0）
            self::assertSame('utf8mb4_general_ci', $table['collation'], '表排序规则不一致：' . $table['table']);
        }
        self::assertContains('news', $names);
        self::assertContains('request_log', $names);
    }

    public function testSlowListRaisesThresholdToFloor(): void
    {
        $result = MonitorService::slowList(1, 5, 1);

        self::assertSame(MonitorService::MIN_SLOW_MS, $result['min_ms']);
        self::assertArrayHasKey('count', $result);
        self::assertArrayHasKey('list', $result);
    }

    public function testSlowListClampsPageSize(): void
    {
        $result = MonitorService::slowList(0, 9999, 500);

        self::assertLessThanOrEqual(20, count($result['list']));
    }

    public function testCleanSlowRejectsDangerousThreshold(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MonitorService::cleanSlow(10, 7);
    }

    public function testCleanSlowRejectsZeroDays(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MonitorService::cleanSlow(500, 0);
    }

    public function testCleanSlowRunsWithSafeArguments(): void
    {
        // 只删 7 天前的慢请求，种子数据不会命中，返回 0 也不会报错
        self::assertIsInt(MonitorService::cleanSlow(500, 7));
    }
}
