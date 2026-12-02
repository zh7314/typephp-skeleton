<?php

declare(strict_types=1);

namespace Tests;

use App\Service\Cms\AdminLogService;
use PHPUnit\Framework\TestCase;
use Support\AdminInput;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * 操作日志：写一行、口令打码、自身不记。
 *
 * 这张表是「操作日志」页面的唯一数据源，之前一直是空的，
 * 所以这里只测三件会静默出错的事：
 * - 写了没（表里能查到）；
 * - `data` 里有没有明文口令（原版原样存，是个坑）；
 * - `adminLog/*` 自己会不会记（会的话翻页就自激）。
 */
final class AdminLogServiceTest extends TestCase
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

    private function logCount(string $where = '1'): int
    {
        /** @var \PDO $pdo */
        $pdo = self::$pdo;

        return (int) $pdo->query('SELECT COUNT(*) FROM typephp_cms.admin_log WHERE ' . $where)->fetchColumn();
    }

    public function testWritesRowWithMaskedPassword(): void
    {
        $before = $this->logCount();
        $request = $this->fakeRequest(['name' => 'admin', 'password' => 'plain-secret']);

        AdminLogService::write($request, ['id' => 5, 'real_name' => '超级管理员'], 'news', 'add');

        self::assertSame($before + 1, $this->logCount());

        /** @var \PDO $pdo */
        $pdo = self::$pdo;
        $row = $pdo->query('SELECT route_name, admin_id, admin_name, data FROM typephp_cms.admin_log ORDER BY id DESC LIMIT 1')
            ->fetch(\PDO::FETCH_ASSOC);

        self::assertSame('news/add', (string) $row['route_name']);
        self::assertSame(5, (int) $row['admin_id']);
        self::assertSame('超级管理员', (string) $row['admin_name']);
        self::assertStringNotContainsString('plain-secret', (string) $row['data'], '口令不能明文落日志');
        self::assertStringContainsString('***', (string) $row['data']);

        $pdo->exec('DELETE FROM typephp_cms.admin_log WHERE id = ' . (int) $pdo->lastInsertId());
    }

    public function testSkipsLogResourceItself(): void
    {
        $before = $this->logCount();
        $request = $this->fakeRequest([]);

        AdminLogService::write($request, ['id' => 5], 'adminLog', 'getList');
        AdminLogService::write($request, ['id' => 5], 'monitor', 'overview');

        self::assertSame($before, $this->logCount(), '日志页与监控轮询不该写日志，否则会自激');
    }

    /**
     * @param array<string, string> $json
     */
    private function fakeRequest(array $json): Request
    {
        return new Request(
            method: 'POST',
            path: '/api/admin/news/add',
            query: [],
            post: [],
            rawBody: json_encode($json, JSON_UNESCAPED_UNICODE),
            clientIp: '127.0.0.1'
        );
    }
}
