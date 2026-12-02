<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Support\ApiResponse;

/**
 * Z1：后台兼容层响应契约（docs §12.1）——HTTP 恒 200，body 用 code/msg/data。
 */
final class ApiResponseTest extends TestCase
{
    public function testOkEnvelope(): void
    {
        $response = ApiResponse::ok(['id' => 1]);

        self::assertSame(200, $response->status);
        self::assertSame(
            '{"code":200,"msg":"success","data":{"id":1}}',
            $response->body
        );
    }

    public function testFailKeepsHttpStatus200(): void
    {
        $response = ApiResponse::fail('记录不存在');

        // 关键约定：失败也必须是 HTTP 200，前端只读 body.code
        self::assertSame(200, $response->status);
        self::assertSame('{"code":400,"msg":"记录不存在","data":null}', $response->body);
    }

    public function testFailCustomCode(): void
    {
        $response = ApiResponse::fail('服务异常', ApiResponse::CODE_ERROR);

        self::assertSame(200, $response->status);
        self::assertStringContainsString('"code":500', $response->body);
    }

    public function testNotFoundUsesCode404(): void
    {
        $response = ApiResponse::notFound('未实现：news/getList');

        self::assertSame(200, $response->status);
        // 斜杠不转义（JSON_UNESCAPED_SLASHES），前端日志里读起来更直白
        self::assertSame('{"code":404,"msg":"未实现：news/getList","data":null}', $response->body);
    }

    public function testPageShapeIsCountAndList(): void
    {
        $response = ApiResponse::page([['id' => 1], ['id' => 2]], 24);

        self::assertSame(200, $response->status);
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded);
        self::assertSame(200, $decoded['code']);
        self::assertSame(24, $decoded['data']['count']);
        self::assertCount(2, $decoded['data']['list']);
        // 与框架原生 {page:{total,items}} 明确区分
        self::assertArrayNotHasKey('total', $decoded['data']);
    }

    public function testChineseIsNotEscaped(): void
    {
        $response = ApiResponse::ok(['title' => '秋叶原']);

        self::assertStringContainsString('秋叶原', $response->body);
        self::assertStringNotContainsString('\u79cb', $response->body);
    }
}
