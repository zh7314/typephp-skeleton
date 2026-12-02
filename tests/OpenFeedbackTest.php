<?php

declare(strict_types=1);

namespace Tests;

use App\Controller\Open\OpenController;
use App\Service\Cms\ResourceService;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * Z7：前台开放接口的留言入口（连真库，不可达则 skip）。
 *
 * 公开写入是最容易被刷的入口：这里验证「空内容拒绝」与「成功写入且字段被截断到上限」，
 * 限流本身依赖 Redis/进程存储，留给 AOT 实测（见 docs §10.47）。
 */
final class OpenFeedbackTest extends TestCase
{
    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));
            $ok = $pdo->query("SHOW TABLES FROM typephp_cms LIKE 'feedback'")->fetchColumn() !== false;
            unset($pdo);
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (!$ok) {
            self::markTestSkipped('typephp_cms 未初始化（02_cms.sql 未执行）');
        }
    }

    public function testEmptyContentIsRejected(): void
    {
        $controller = new OpenController();
        $response = $controller->feedback(new Request(method: 'POST', path: '/message/feedback', post: ['content' => '   ']));

        self::assertStringContainsString('留言内容不能为空', $response->body);
        self::assertSame(200, $response->status, '业务失败也必须 HTTP 200');
    }

    public function testFeedbackIsStoredAndLongNickIsTruncated(): void
    {
        $controller = new OpenController();
        $response = $controller->feedback(new Request(
            method: 'POST',
            path: '/message/feedback',
            post: [
                'content' => 'Z7 单测留言',
                'nick_name' => str_repeat('名', 80),
                'contact' => 'unit@example.com',
                'platform' => 'h5',
                'lang' => 'zh-cn',
            ],
            clientIp: '203.0.113.9'
        ));

        $decoded = json_decode($response->body, true);
        self::assertSame(200, $decoded['code']);
        $id = (int) ($decoded['data']['id'] ?? 0);
        self::assertGreaterThan(0, $id);

        try {
            $row = ResourceService::getOne('feedback', ['id' => (string) $id]);
            self::assertSame('Z7 单测留言', $row['content']);
            self::assertSame(20, mb_strlen((string) $row['nick_name']), '昵称应按 20 字截断（列宽 30）');
            self::assertSame('h5', $row['platform']);
        } finally {
            ResourceService::remove('feedback', ['id' => (string) $id]);
        }
    }
}
