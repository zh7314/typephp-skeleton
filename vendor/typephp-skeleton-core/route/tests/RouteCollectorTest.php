<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Route\RouteCollector;

final class RouteCollectorTest extends TestCase
{
    public function testGetRegistersRouteWithNormalizedMethod(): void
    {
        $collector = new RouteCollector();
        $route = $collector->get('/ping', ['PingController', 'index'], 'ping');

        self::assertSame(['GET'], $route->methods);
        self::assertSame('/ping', $route->path);
        self::assertSame('ping', $route->name);
        self::assertTrue($route->static);
        self::assertCount(1, $collector->getRoutes());
    }

    public function testAllVerbsAreRegistered(): void
    {
        $collector = new RouteCollector();
        foreach (['post', 'put', 'patch', 'delete', 'head', 'options'] as $verb) {
            $collector->{$verb}('/x', ['C', $verb]);
        }
        $collector->any('/y', ['C', 'any']);

        $methods = [];
        foreach ($collector->getRoutes() as $route) {
            $methods[] = implode(',', $route->methods);
        }
        self::assertSame(['POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS', '*'], $methods);
    }

    public function testGroupAppliesPrefixAndInheritsMiddleware(): void
    {
        $collector = new RouteCollector();
        $collector->group('/admin', function (RouteCollector $r): void {
            $r->get('/users', ['AdminUserController', 'index']);
            $r->group('/api', function (RouteCollector $r2): void {
                $r2->get('/stats', ['StatsController', 'index']);
            }, ['middleware' => ['AuthMiddleware']]);
        }, ['middleware' => ['AccessLogMiddleware']]);

        $routes = $collector->getRoutes();
        self::assertSame('/admin/users', $routes[0]->path);
        self::assertSame(['AccessLogMiddleware'], $routes[0]->middleware);
        self::assertSame('/admin/api/stats', $routes[1]->path);
        self::assertSame(['AccessLogMiddleware', 'AuthMiddleware'], $routes[1]->middleware);
    }

    public function testGroupWithRootPathKeepsPrefixOnly(): void
    {
        $collector = new RouteCollector();
        $collector->group('/admin', function (RouteCollector $r): void {
            $r->get('/', ['AdminController', 'index']);
        });

        self::assertSame('/admin', $collector->getRoutes()[0]->path);
    }

    public function testResourceRegistersRestfulRoutes(): void
    {
        $collector = new RouteCollector();
        $collector->resource('/admin/users', 'AdminUserController');

        $pairs = [];
        foreach ($collector->getRoutes() as $route) {
            $pairs[] = implode('|', $route->methods) . ' ' . $route->path . ' ' . $route->handler[1];
        }

        self::assertSame([
            'GET /admin/users index',
            'GET /admin/users/create create',
            'POST /admin/users store',
            'GET /admin/users/{id} show',
            'GET /admin/users/{id}/edit edit',
            'PUT /admin/users/{id} update',
            'PATCH /admin/users/{id} update',
            'DELETE /admin/users/{id} destroy',
        ], $pairs);
    }

    public function testDuplicateNameKeepsLastRegistration(): void
    {
        $collector = new RouteCollector();
        $collector->get('/old', ['A', 'old'], 'same');
        $collector->get('/new', ['A', 'new'], 'same');

        $route = $collector->routeByName('same');
        self::assertNotNull($route);
        self::assertSame('/new', $route->path);
        self::assertNull($collector->routeByName('missing'));
    }

    public function testFallbackIsStoredSeparately(): void
    {
        $collector = new RouteCollector();
        self::assertNull($collector->fallbackRoute());

        $fallback = $collector->fallback(['ErrorController', 'notFound']);
        self::assertSame($fallback, $collector->fallbackRoute());
        self::assertSame('__fallback', $fallback->name);
        // fallback 不进路由表，避免被当作普通路由分发
        self::assertCount(0, $collector->getRoutes());
    }

    public function testStaticRouteIsNotAddedToDynamicList(): void
    {
        $collector = new RouteCollector();
        $collector->get('/static', ['A', 'a']);
        $collector->get('/user/{id}', ['A', 'b']);

        self::assertCount(1, $collector->dynamicRoutes());
        self::assertArrayHasKey('/static', $collector->staticIndex()['GET']);
    }
}
