<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cors\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Cors\CorsMiddleware;
use TypePhpSkeleton\Cors\CorsPolicy;

final class CorsMiddlewareTest extends TestCase
{
    private function request(string $method, array $headers): Request
    {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }

        return new Request(
            method: $method,
            path: '/api/test/random',
            headers: $lower,
        );
    }

    public function testRequestWithoutOriginIsUntouched(): void
    {
        $middleware = new CorsMiddleware(new CorsPolicy(['*']));
        $called = false;

        $response = $middleware->process(
            $this->request('GET', []),
            function (Request $request) use (&$called): Response {
                $called = true;
                return Response::json(['ok' => true]);
            }
        );

        self::assertTrue($called);
        self::assertSame([], self::corsHeaders($response));
    }

    public function testActualRequestGetsCorsHeadersAndKeepsExistingVary(): void
    {
        $middleware = new CorsMiddleware(new CorsPolicy(['https://a.example'], exposeHeaders: ['X-Request-Id']));

        $response = $middleware->process(
            $this->request('GET', ['Origin' => 'https://a.example']),
            static fn (Request $request): Response => Response::json(['ok' => true])->withHeader('Vary', 'Accept-Encoding')
        );

        self::assertSame('https://a.example', $response->headers['Access-Control-Allow-Origin']);
        self::assertSame('Accept-Encoding, Origin', $response->headers['Vary'], 'Vary 必须合并而不是覆盖');
        self::assertSame('X-Request-Id', $response->headers['Access-Control-Expose-Headers']);
        self::assertSame(200, $response->status);
    }

    public function testDeniedOriginPassesThroughWithoutCorsHeaders(): void
    {
        $middleware = new CorsMiddleware(new CorsPolicy(['https://a.example']));

        $response = $middleware->process(
            $this->request('GET', ['Origin' => 'https://b.example']),
            static fn (Request $request): Response => Response::json(['ok' => true])
        );

        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $response->headers);
        self::assertSame(200, $response->status);
    }

    public function testPreflightShortCircuitsWith204AndDoesNotReachHandler(): void
    {
        $middleware = new CorsMiddleware(new CorsPolicy(['https://a.example'], maxAge: 60));
        $called = false;

        $response = $middleware->process(
            $this->request('OPTIONS', [
                'Origin' => 'https://a.example',
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'content-type',
            ]),
            function (Request $request) use (&$called): Response {
                $called = true;
                return Response::text('nope');
            }
        );

        self::assertFalse($called, '预检必须在路由之前短路');
        self::assertSame(204, $response->status);
        self::assertSame('', $response->body);
        self::assertSame('https://a.example', $response->headers['Access-Control-Allow-Origin']);
        self::assertSame('60', $response->headers['Access-Control-Max-Age']);
    }

    public function testPreflightFromDeniedOriginIsStill204WithoutAllowOrigin(): void
    {
        $middleware = new CorsMiddleware(new CorsPolicy(['https://a.example']));

        $response = $middleware->process(
            $this->request('OPTIONS', [
                'Origin' => 'https://b.example',
                'Access-Control-Request-Method' => 'GET',
            ]),
            static fn (Request $request): Response => Response::text('should not run')
        );

        self::assertSame(204, $response->status);
        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $response->headers);
        self::assertArrayHasKey('Vary', $response->headers);
    }

    public function testOptionsWithoutRequestMethodIsNotTreatedAsPreflight(): void
    {
        $middleware = new CorsMiddleware(new CorsPolicy(['https://a.example']));
        $called = false;

        $response = $middleware->process(
            $this->request('OPTIONS', ['Origin' => 'https://a.example']),
            function (Request $request) use (&$called): Response {
                $called = true;
                return Response::json(['method' => 'OPTIONS']);
            }
        );

        self::assertTrue($called, '缺少 Access-Control-Request-Method 的 OPTIONS 是普通请求');
        self::assertSame('https://a.example', $response->headers['Access-Control-Allow-Origin']);
    }

    public function testDisabledPolicyIsPurePassthrough(): void
    {
        $middleware = new CorsMiddleware(new CorsPolicy(['*'], enabled: false));
        $called = false;

        $response = $middleware->process(
            $this->request('OPTIONS', [
                'Origin' => 'https://a.example',
                'Access-Control-Request-Method' => 'GET',
            ]),
            function (Request $request) use (&$called): Response {
                $called = true;
                return Response::json(['ok' => true]);
            }
        );

        self::assertTrue($called);
        self::assertSame([], self::corsHeaders($response));
    }

    /**
     * 只看 CORS 相关头：Response::json 自带 Content-Type，不能对 headers 整体做相等断言。
     *
     * @return array<string, string>
     */
    private static function corsHeaders(Response $response): array
    {
        $cors = [];
        foreach ($response->headers as $name => $value) {
            if (stripos($name, 'access-control-') === 0 || strcasecmp($name, 'vary') === 0) {
                $cors[$name] = $value;
            }
        }

        return $cors;
    }
}
