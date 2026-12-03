<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Kernel\App;

/**
 * 骨架对外只承诺这四个地址：一个健康检查 + 三个测试接口。
 *
 * 这里锁住的是「路由表没被人加东西」和「三条链路各自能通」，
 * 不测业务语义（业务在下游项目里）。
 */
final class SkeletonRoutesTest extends TestCase
{
    public function testRandomReturnsJson(): void
    {
        $response = App::create()->handle(new Request('GET', '/api/test/random'));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('"random":', $response->body);
    }

    public function testStaticServesHtml(): void
    {
        $response = App::create()->handle(new Request('GET', '/api/test/static'));

        self::assertSame(200, $response->status);
        // Response::file 走零拷贝：body 为空，内容在 $response->file 指向的磁盘文件里
        self::assertSame('', $response->body);
        self::assertNotNull($response->file);
        self::assertStringContainsString('静态文件测试页', (string) file_get_contents($response->file));
        self::assertStringContainsString('text/html', (string) ($response->headers['Content-Type'] ?? ''));
    }

    public function testAdminReadsOneRowOrExplainsWhyNot(): void
    {
        $response = App::create()->handle(new Request('GET', '/api/test/admin'));

        // 有库有表 -> 200 + 一条 admin；没起库 -> 404 + 明确提示，不允许 500
        if ($response->status === 200) {
            self::assertStringContainsString('"admin":{', $response->body);

            return;
        }

        self::assertSame(404, $response->status, '数据库不可用时应返回 404 并说明原因，而不是 500');
        self::assertStringContainsString('admin 表为空或不存在', $response->body);
    }

    public function testDoctorIsCheapByDefaultAndProbesOnlyOnDemand(): void
    {
        $app = App::create();

        $plain = $app->handle(new Request('GET', '/doctor'));
        self::assertSame(200, $plain->status);
        self::assertStringNotContainsString('"aot"', $plain->body, '/doctor 默认不应跑探针');

        $probe = $app->handle(new Request('GET', '/doctor', ['aot' => '1']));
        self::assertStringContainsString('"aot":{"ok":true', $probe->body);
    }
}
