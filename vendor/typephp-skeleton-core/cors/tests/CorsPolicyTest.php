<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cors\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Cors\CorsPolicy;

final class CorsPolicyTest extends TestCase
{
    public function testBareWildcardAllowsEverythingAndReturnsStar(): void
    {
        $policy = new CorsPolicy(['*']);

        self::assertTrue($policy->allowsOrigin('https://anything.example'));
        self::assertSame('*', $policy->allowOriginValue('https://anything.example'));
    }

    public function testEmptyWhitelistDeniesEverything(): void
    {
        $policy = new CorsPolicy([]);

        self::assertFalse($policy->allowsOrigin('https://a.example'));
        self::assertSame([], $policy->responseHeaders('https://a.example'));
    }

    public function testExactOriginMatchIsCaseInsensitive(): void
    {
        $policy = new CorsPolicy(['https://Admin.Example.com']);

        self::assertTrue($policy->allowsOrigin('https://admin.example.com'));
        self::assertSame('https://admin.example.com', $policy->allowOriginValue('https://admin.example.com'));
        self::assertFalse($policy->allowsOrigin('https://evil.example.com'));
    }

    public function testSubdomainWildcardMatchesOnlyRealSubdomains(): void
    {
        $policy = new CorsPolicy(['*.example.com']);

        self::assertTrue($policy->allowsOrigin('https://a.example.com'));
        self::assertTrue($policy->allowsOrigin('http://deep.sub.example.com'));
        self::assertTrue($policy->allowsOrigin('https://a.example.com:8443'));
        self::assertFalse($policy->allowsOrigin('https://evil-example.com'), '不能因为后缀包含 example.com 就放行');
        self::assertFalse($policy->allowsOrigin('https://example.com'), '裸域不在 *. 的范围内');
    }

    public function testSchemeSpecificSubdomainWildcard(): void
    {
        $policy = new CorsPolicy(['https://*.example.com']);

        self::assertTrue($policy->allowsOrigin('https://a.example.com'));
        self::assertFalse($policy->allowsOrigin('http://a.example.com'), '协议不符应拒绝');
    }

    public function testCredentialsForceOriginEcho(): void
    {
        $policy = new CorsPolicy(['*'], credentials: true);

        self::assertSame('https://a.example', $policy->allowOriginValue('https://a.example'));

        $headers = $policy->responseHeaders('https://a.example');
        self::assertSame('https://a.example', $headers['Access-Control-Allow-Origin']);
        self::assertSame('true', $headers['Access-Control-Allow-Credentials']);
        self::assertSame('Origin', $headers['Vary']);
    }

    public function testResponseHeadersIncludeExposeHeaders(): void
    {
        $policy = new CorsPolicy(['https://a.example'], exposeHeaders: ['X-Request-Id']);

        $headers = $policy->responseHeaders('https://a.example');
        self::assertSame('X-Request-Id', $headers['Access-Control-Expose-Headers']);
        self::assertArrayNotHasKey('Access-Control-Allow-Credentials', $headers);
    }

    public function testDeniedOriginGetsNoHeaders(): void
    {
        $policy = new CorsPolicy(['https://a.example']);

        self::assertSame([], $policy->responseHeaders('https://b.example'));
    }

    public function testPreflightHeadersForAllowedRequest(): void
    {
        $policy = new CorsPolicy(['https://a.example'], headers: ['Content-Type'], maxAge: 600);

        $headers = $policy->preflightHeaders('https://a.example', 'post');

        self::assertSame('https://a.example', $headers['Access-Control-Allow-Origin']);
        self::assertSame('Content-Type', $headers['Access-Control-Allow-Headers']);
        self::assertSame('600', $headers['Access-Control-Max-Age']);
        self::assertStringContainsString('Origin', $headers['Vary']);
        self::assertStringContainsString('Access-Control-Request-Method', $headers['Vary']);
    }

    public function testPreflightEchoesRequestedHeadersWhenConfiguredWithStar(): void
    {
        $policy = new CorsPolicy(['*'], headers: ['*']);

        $headers = $policy->preflightHeaders('https://a.example', 'GET', 'X-Trace-Id, X-Foo');

        self::assertSame('X-Trace-Id, X-Foo', $headers['Access-Control-Allow-Headers']);
    }

    public function testPreflightForDeniedOriginHasOnlyVary(): void
    {
        $policy = new CorsPolicy(['https://a.example']);

        $headers = $policy->preflightHeaders('https://b.example', 'GET');

        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $headers);
        self::assertArrayHasKey('Vary', $headers);
    }

    public function testPreflightForDisallowedMethodHasOnlyVary(): void
    {
        $policy = new CorsPolicy(['https://a.example'], methods: ['GET', 'POST']);

        $headers = $policy->preflightHeaders('https://a.example', 'DELETE');

        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $headers);
        self::assertArrayHasKey('Vary', $headers);
    }
}
