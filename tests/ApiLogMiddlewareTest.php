<?php

declare(strict_types=1);

namespace Tests;

use App\Middleware\ApiLogMiddleware;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * 前台请求日志：进一次、出一次，两段都落到 request_log。
 *
 * 后台「监控 → 慢请求」是用 `return_at - create_at` 算的，只写请求不写返回，
 * 那个列表永远是空的 —— 所以这里必须断言 `return_at` 非空。
 */
final class ApiLogMiddlewareTest extends TestCase
{
    private static ?\PDO $pdo = null;

    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));
            $ok = $pdo->query("SHOW TABLES FROM typephp_cms LIKE 'request_log'")->fetchColumn() !== false;
            self::$pdo = $ok ? $pdo : null;
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (self::$pdo === null) {
            self::markTestSkipped('typephp_cms 未初始化');
        }
    }

    public function testWritesRequestAndReturnRows(): void
    {
        $request = new Request(
            method: 'GET',
            path: '/open/test',
            query: [],
            post: [],
            headers: [],
            rawBody: '',
            clientIp: '127.0.0.1'
        );

        // 用「兼容层真实形态」的响应体（ApiResponse 自己 json_encode），不要用 Response::json，
        // 后者会把入参包成 {code:0,data:...}，与后台契约不是一回事
        $response = (new ApiLogMiddleware())->process(
            $request,
            static fn (Request $req): Response => new Response(
                status: 200,
                body: '{"code":200,"msg":"success","data":{"k":"v"}}'
            )
        );

        self::assertSame(200, $response->status);

        /** @var \PDO $pdo */
        $pdo = self::$pdo;
        $row = $pdo->query("SELECT id, method, url, data, return_at, duration_ms FROM typephp_cms.request_log WHERE url = '/open/test' ORDER BY id DESC LIMIT 1")
            ->fetch(\PDO::FETCH_ASSOC);

        self::assertNotFalse($row, 'request_log 没有写入');
        self::assertSame('GET', (string) $row['method']);
        self::assertNotNull($row['return_at'], 'return_at 必须回写，否则慢请求算不出来');
        self::assertNotNull($row['duration_ms'], 'duration_ms 必须回写，否则慢请求只能回到 TIMESTAMPDIFF 全表扫');
        self::assertGreaterThanOrEqual(0, (int) $row['duration_ms']);
        self::assertStringContainsString('success', (string) $row['data']);
        self::assertStringNotContainsString('"data"', (string) $row['data'], '成功响应不该把业务 data 存进日志表');

        $pdo->exec('DELETE FROM typephp_cms.request_log WHERE id = ' . (int) $row['id']);
    }
}
