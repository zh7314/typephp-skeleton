<?php

declare(strict_types=1);

namespace Tests;

use App\Service\Cms\LogPruner;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 日志水位清理：只删老行、只删白名单表、日期算法正确。
 *
 * 清理是「按概率顺手做」的旁路，出错会静默 —— 所以更要钉住三件事：
 * - cutoff 真的是 N 天前（算错就等于删了不该删的）；
 * - 只按 create_at 删，不碰新行；
 * - 表名不在白名单时什么都不做（防止拼错表名把业务表清了）。
 */
final class LogPrunerTest extends TestCase
{
    private static ?\PDO $pdo = null;

    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));
            $ok = $pdo->query("SHOW TABLES FROM typephp_cms LIKE 'admin_log'")->fetchColumn() !== false;
            self::$pdo = $ok ? $pdo : null;
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (self::$pdo === null) {
            self::markTestSkipped('typephp_cms 未初始化');
        }
    }

    public function testCutoffIsNDaysAgo(): void
    {
        $ts = strtotime(LogPruner::cutoff(90));
        self::assertNotFalse($ts);
        self::assertSame(90, (int) round((time() - $ts) / 86400));

        $ts7 = strtotime(LogPruner::cutoff(7));
        self::assertSame(7, (int) round((time() - $ts7) / 86400));
    }

    public function testPruneRemovesOnlyOldRows(): void
    {
        $table = 'typephp_cms.admin_log';
        $marker = '/z9-prune-' . bin2hex(random_bytes(4));

        $oldIds = [];
        for ($i = 0; $i < 2; $i++) {
            $oldIds[] = (new Builder())->table($table)->insert([
                'method' => 'GET',
                'url' => $marker . '-' . $i,
                'route_name' => 'prune/test',
                'path' => $marker,
                'request_ip' => '127.0.0.1',
                'data' => '{}',
                'admin_id' => 0,
                'admin_name' => 'prune-test',
                'route_desc' => 'prune',
                'create_at' => '2000-01-01 00:00:00',
                'update_at' => '2000-01-01 00:00:00',
            ]);
        }

        $freshId = (new Builder())->table($table)->insert([
            'method' => 'GET',
            'url' => $marker . '-fresh',
            'route_name' => 'prune/test',
            'path' => $marker,
            'request_ip' => '127.0.0.1',
            'data' => '{}',
            'admin_id' => 0,
            'admin_name' => 'prune-test',
            'route_desc' => 'prune',
        ]);

        $deleted = LogPruner::prune($table, '2000-01-02 00:00:00', 10);
        self::assertGreaterThanOrEqual(2, $deleted);

        foreach ($oldIds as $id) {
            $left = (new Builder())->table($table)->where('id', $id)->first();
            self::assertNull($left, '老行应被删除：' . $id);
        }
        $fresh = (new Builder())->table($table)->where('id', $freshId)->first();
        self::assertNotNull($fresh, '新行不得被删');

        (new Builder())->table($table)->where('id', $freshId)->delete();
    }

    public function testPruneRefusesUnknownTable(): void
    {
        self::assertSame(0, LogPruner::prune('typephp_cms.news', '2099-01-01 00:00:00', 10));
    }

    public function testMaybePruneNeverThrows(): void
    {
        // 概率 1/200，跑 400 次基本必中一次；表远低于水位，命中时只做一次 count
        for ($i = 0; $i < 400; $i++) {
            LogPruner::maybePrune();
        }
        self::assertTrue(true);
    }
}
