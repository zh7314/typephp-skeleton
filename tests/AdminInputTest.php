<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Support\AdminInput;
use TypePhpSkeleton\Contracts\Request;

/**
 * Z2：`AdminInput` 是兼容层所有端点取参数的唯一入口，
 * 一旦 JSON 兜底或压平规则错位，表现为「前端传了参数后端当空值」，很难排查。
 */
final class AdminInputTest extends TestCase
{
    public function testJsonBodyIsParsedWhenFormIsEmpty(): void
    {
        $request = new Request(
            method: 'POST',
            path: '/api/admin/login',
            query: [],
            post: [],
            rawBody: '{"name":"admin","password":"admin","pageSize":20}'
        );

        self::assertSame('admin', AdminInput::get($request, 'name'));
        self::assertSame(20, AdminInput::int($request, 'pageSize'));
    }

    public function testFormWinsOverJsonBody(): void
    {
        $request = new Request(
            method: 'POST',
            path: '/api/admin/login',
            post: ['name' => 'form-name'],
            rawBody: '{"name":"json-name"}'
        );

        self::assertSame('form-name', AdminInput::get($request, 'name'));
    }

    public function testNestedJsonIsFlattenedLikeFormKeys(): void
    {
        $request = new Request(
            method: 'POST',
            path: '/api/admin/news/getList',
            rawBody: '{"where":{"status":10,"title":""},"page":2}'
        );

        self::assertSame(['status' => '10'], AdminInput::group($request, 'where'));
        self::assertSame(2, AdminInput::int($request, 'page'));
    }

    public function testNullAndBooleanValues(): void
    {
        $request = new Request(
            method: 'POST',
            path: '/api/admin/news/getList',
            rawBody: '{"where":{"title":null,"isTop":true,"isHide":false}}'
        );

        // null 视为未传（过滤条件非空才生效），布尔压成 1/0
        self::assertSame(['isTop' => '1', 'isHide' => '0'], AdminInput::group($request, 'where'));
    }

    public function testMissingParameterFallsBackToDefault(): void
    {
        $request = new Request(method: 'POST', path: '/api/admin/getInfo', rawBody: '{}');

        self::assertSame('', AdminInput::get($request, 'nothing'));
        self::assertSame(7, AdminInput::int($request, 'nothing', 7));
    }

    /**
     * 同一份 body 被反复读取（监控页一个请求调 12 次 `AdminInput::get/int`）时，
     * 结果必须稳定 —— 解析结果缓存在 Request 上，不能第二次就读出别的形状。
     */
    public function testRepeatedReadsShareOneParsedBody(): void
    {
        $request = new Request(
            method: 'POST',
            path: '/api/admin/monitor/overview',
            rawBody: '{"where":{"status":"10"},"page":"3","days":7}'
        );

        $body = $request->flattenedJsonBody();
        self::assertSame('10', $body['where[status]'] ?? null);
        self::assertSame($body, $request->flattenedJsonBody(), '二次读取应命中缓存且结果一致');

        for ($i = 0; $i < 5; $i++) {
            self::assertSame(['status' => '10'], AdminInput::group($request, 'where'));
            self::assertSame(3, AdminInput::int($request, 'page'));
            self::assertSame(7, AdminInput::int($request, 'days'));
        }
    }
}
