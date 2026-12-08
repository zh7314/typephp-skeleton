<?php

declare(strict_types=1);

namespace TypePhpSkeleton\InternalApi\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\InternalApi\InternalTokenMiddleware;

final class InternalApiTest extends TestCase
{
    protected function setUp(): void
    {
        Repository::reset();
    }

    public function testValidTokenPassesThrough(): void
    {
        $middleware = new InternalTokenMiddleware('secret');
        $request = new Request('POST', '/internal/socket/push', headers: ['x-internal-token' => 'secret']);

        $response = $middleware->process($request, static fn (Request $r): Response => Response::json(['ok' => true]));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('"ok":true', $response->body);
    }

    public function testWrongOrMissingTokenIsForbidden(): void
    {
        $middleware = new InternalTokenMiddleware('secret');
        $handler = static fn (Request $r): Response => Response::json(['ok' => true]);

        $wrong = $middleware->process(
            new Request('POST', '/internal/x', headers: ['x-internal-token' => 'nope']),
            $handler
        );
        $missing = $middleware->process(new Request('POST', '/internal/x'), $handler);

        self::assertSame(403, $wrong->status);
        self::assertSame(403, $missing->status);
    }

    public function testEmptyConfiguredTokenFailsClosed(): void
    {
        $middleware = new InternalTokenMiddleware('');
        $request = new Request('POST', '/internal/x', headers: ['x-internal-token' => 'anything']);

        $response = $middleware->process($request, static fn (Request $r): Response => Response::json(['ok' => true]));

        self::assertSame(500, $response->status);
    }
}
