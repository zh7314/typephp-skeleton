<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Route\Dispatcher;
use TypePhpSkeleton\Route\DispatchResult;
use TypePhpSkeleton\Route\RouteCollector;

final class DispatcherTest extends TestCase
{
    private function collector(): RouteCollector
    {
        $collector = new RouteCollector();
        $collector->get('/ping', ['PingController', 'index']);
        $collector->get('/user/{id:\d+}', ['UserController', 'show']);
        $collector->get('/user/{id:\d+}/edit', ['UserController', 'edit']);
        $collector->post('/user/{id:\d+}', ['UserController', 'update']);
        $collector->get('/file/{path:.+}', ['FileController', 'show']);
        return $collector;
    }

    public function testStaticHit(): void
    {
        $dispatcher = new Dispatcher($this->collector());
        $result = $dispatcher->dispatch('GET', '/ping');

        self::assertTrue($result->isFound());
        self::assertNotNull($result->route);
        self::assertSame('/ping', $result->route->path);
        self::assertSame([], $result->params);
    }

    public function testStaticHitIsMethodInsensitive(): void
    {
        $dispatcher = new Dispatcher($this->collector());
        self::assertTrue($dispatcher->dispatch('get', '/ping')->isFound());
    }

    public function testDynamicHitExtractsParameters(): void
    {
        $dispatcher = new Dispatcher($this->collector());
        $result = $dispatcher->dispatch('GET', '/user/42');

        self::assertTrue($result->isFound());
        self::assertSame(['id' => '42'], $result->params);
        self::assertSame('42', $result->param('id'));
    }

    public function testConstraintMismatchFallsThroughTo404(): void
    {
        $dispatcher = new Dispatcher($this->collector());
        $result = $dispatcher->dispatch('GET', '/user/abc');

        self::assertTrue($result->isNotFound());
        self::assertNull($result->route);
    }

    public function testGreedyConstraintMatchesSlashes(): void
    {
        $dispatcher = new Dispatcher($this->collector());
        $result = $dispatcher->dispatch('GET', '/file/a/b/c.txt');

        self::assertTrue($result->isFound());
        self::assertSame('a/b/c.txt', $result->param('path'));
    }

    public function testTrailingSlashIsNormalized(): void
    {
        $dispatcher = new Dispatcher($this->collector());
        self::assertTrue($dispatcher->dispatch('GET', '/ping/')->isFound());
        self::assertTrue($dispatcher->dispatch('GET', '/user/7/')->isFound());
    }

    public function testWrongMethodReturns405WithSortedAllowList(): void
    {
        $dispatcher = new Dispatcher($this->collector());

        $static = $dispatcher->dispatch('POST', '/ping');
        self::assertTrue($static->isMethodNotAllowed());
        self::assertSame(['GET', 'HEAD'], $static->allowed);

        $dynamic = $dispatcher->dispatch('DELETE', '/user/9');
        self::assertTrue($dynamic->isMethodNotAllowed());
        self::assertSame(['GET', 'HEAD', 'POST'], $dynamic->allowed);
    }

    public function testHeadFallsBackToGet(): void
    {
        $dispatcher = new Dispatcher($this->collector());
        $result = $dispatcher->dispatch('HEAD', '/user/42');

        self::assertTrue($result->isFound());
        self::assertSame(['id' => '42'], $result->params);
    }

    public function testAnyMatchesEveryMethod(): void
    {
        $collector = new RouteCollector();
        $collector->any('/any', ['AnyController', 'handle']);
        $dispatcher = new Dispatcher($collector);

        foreach (['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS'] as $method) {
            self::assertTrue($dispatcher->dispatch($method, '/any')->isFound(), $method);
        }
    }

    public function testFallbackRouteIsReturnedWith404Status(): void
    {
        $collector = new RouteCollector();
        $collector->get('/ping', ['PingController', 'index']);
        $collector->fallback(['ErrorController', 'notFound']);
        $dispatcher = new Dispatcher($collector);

        $result = $dispatcher->dispatch('GET', '/no/such/path');
        self::assertSame(DispatchResult::STATUS_NOT_FOUND, $result->status);
        self::assertNotNull($result->route);
        self::assertSame('no/such/path', $result->param('path'));
    }

    public function testRootPathDispatch(): void
    {
        $collector = new RouteCollector();
        $collector->get('/', ['IndexController', 'index']);
        $dispatcher = new Dispatcher($collector);

        self::assertTrue($dispatcher->dispatch('GET', '/')->isFound());
        self::assertTrue($dispatcher->dispatch('GET', '')->isFound());
    }

    public function testFirstRegisteredDynamicRouteWins(): void
    {
        $collector = new RouteCollector();
        $collector->get('/x/{a}', ['A', 'first']);
        $collector->get('/x/{b}', ['B', 'second']);
        $dispatcher = new Dispatcher($collector);

        $route = $dispatcher->dispatch('GET', '/x/1')->route;
        self::assertNotNull($route);
        self::assertSame('A', $route->handler[0]);
    }

    public function testDispatchThrough5000RoutesStaysFast(): void
    {
        $collector = new RouteCollector();
        for ($i = 0; $i < 5000; $i++) {
            $collector->get('/r' . $i . '/{id:\d+}', ['C', 'm']);
        }
        $collector->get('/target/{id:\d+}', ['TargetController', 'show']);
        $dispatcher = new Dispatcher($collector);

        // 静态路由不受 5000 条影响
        $collector->get('/static-hit', ['S', 'hit']);
        $staticStart = hrtime(true);
        for ($i = 0; $i < 10000; $i++) {
            $dispatcher->dispatch('GET', '/static-hit');
        }
        $staticNs = hrtime(true) - $staticStart;

        // 最坏情况：命中最后注册的动态路由，要扫过前 5000 条
        $dynamicStart = hrtime(true);
        for ($i = 0; $i < 200; $i++) {
            $result = $dispatcher->dispatch('GET', '/target/9');
            self::assertTrue($result->isFound());
        }
        $dynamicNs = hrtime(true) - $dynamicStart;

        $staticAvgUs = $staticNs / 10000 / 1000;
        $dynamicAvgUs = $dynamicNs / 200 / 1000;

        // 阈值放宽到 10 倍余量，避免 CI 抖动误报；本机实测静态约 0.3μs、最坏动态约 380μs
        self::assertLessThan(50.0, $staticAvgUs, '静态路由平均分发耗时过高');
        self::assertLessThan(5000.0, $dynamicAvgUs, '5000 条路由下最坏动态分发耗时过高');
    }
}
