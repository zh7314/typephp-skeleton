<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\Request;

final class RequestTest extends TestCase
{
    public function testQueryParamReturnsValueAndDefault(): void
    {
        $request = new Request('GET', '/', ['page' => '2']);

        self::assertSame('2', $request->queryParam('page'));
        self::assertSame('1', $request->queryParam('size', '1'));
    }

    public function testInputPrefersPostOverQuery(): void
    {
        $request = new Request('POST', '/save', ['name' => 'query'], ['name' => 'post']);

        self::assertSame('post', $request->input('name'));
        self::assertSame('query', $request->queryParam('name'));
    }

    public function testHeaderLookupIsCaseInsensitive(): void
    {
        $request = new Request('GET', '/', headers: ['x-request-id' => 'abc']);

        self::assertSame('abc', $request->header('X-Request-Id'));
        self::assertSame('none', $request->header('X-Missing', 'none'));
    }

    public function testCookieAndMethodHelpers(): void
    {
        $request = new Request('post', '/', cookies: ['sid' => 's1']);

        self::assertSame('s1', $request->cookie('sid'));
        self::assertSame('', $request->cookie('nope'));
        self::assertTrue($request->isMethod('POST'));
        self::assertFalse($request->isMethod('GET'));
    }

    public function testDefaultsAreEmpty(): void
    {
        $request = new Request('GET', '/');

        self::assertSame([], $request->query);
        self::assertSame([], $request->post);
        self::assertSame('', $request->body());
        self::assertSame('', $request->clientIp);
    }

    public function testBodyIsLazyAndCached(): void
    {
        $provider = new CountingBodyProvider('{"a":1}');
        $request = new Request('POST', '/', bodyProvider: $provider);

        // 构造时不取体：大上传请求只要不读 body 就不该产生整包拷贝
        self::assertSame(0, $provider->calls);
        self::assertSame(['a' => 1], $request->jsonBody());
        self::assertSame(1, $provider->calls);
        // 解析结果与原始体都缓存，重复读不再问来源
        self::assertSame(['a' => 1], $request->jsonBody());
        self::assertSame('{"a":1}', $request->body());
        self::assertSame(1, $provider->calls);
    }
}

/** 测试用惰性体来源：记录被问了几次 */
final class CountingBodyProvider implements \TypePhpSkeleton\Contracts\RequestBodyProviderInterface
{
    public int $calls = 0;

    public function __construct(private readonly string $payload)
    {
    }

    public function body(): string
    {
        $this->calls++;

        return $this->payload;
    }
}
