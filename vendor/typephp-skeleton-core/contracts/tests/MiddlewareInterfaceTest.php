<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/** 透传中间件：调用 $handler 并把响应原样返回 */
final class PassThroughMiddleware implements MiddlewareInterface
{
    /** @var array<int, string> */
    public array $trace = [];

    public function process(Request $request, callable $handler): Response
    {
        $this->trace[] = 'before';
        $response = $handler($request);
        $this->trace[] = 'after';
        return $response;
    }
}

/** 短路中间件：不调用 $handler */
final class ShortCircuitMiddleware implements MiddlewareInterface
{
    public function process(Request $request, callable $handler): Response
    {
        return Response::error('blocked', 403);
    }
}

final class MiddlewareInterfaceTest extends TestCase
{
    public function testOnionOrderAroundHandler(): void
    {
        $middleware = new PassThroughMiddleware();
        $response = $middleware->process(
            new Request('GET', '/'),
            static fn (Request $r): Response => Response::text('inner')
        );

        self::assertSame(['before', 'after'], $middleware->trace);
        self::assertSame('inner', $response->body);
    }

    public function testShortCircuitSkipsHandler(): void
    {
        $called = false;
        $response = (new ShortCircuitMiddleware())->process(
            new Request('GET', '/'),
            static function (Request $r) use (&$called): Response {
                $called = true;
                return Response::text('never');
            }
        );

        self::assertFalse($called);
        self::assertSame(403, $response->status);
    }
}
