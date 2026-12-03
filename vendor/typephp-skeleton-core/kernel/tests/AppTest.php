<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Kernel\Tests\Fixtures\ControllerMiddleware;
use TypePhpSkeleton\Kernel\Tests\Fixtures\FixtureController;
use TypePhpSkeleton\Kernel\Tests\Fixtures\GlobalMiddleware;
use TypePhpSkeleton\Kernel\Tests\Fixtures\MethodMiddleware;
use TypePhpSkeleton\Kernel\Tests\Fixtures\RecordingMiddleware;
use TypePhpSkeleton\Kernel\Tests\Fixtures\RouteMiddleware;
use TypePhpSkeleton\Kernel\Tests\Fixtures\ShortCircuitMiddleware;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Kernel\App;
use TypePhpSkeleton\Kernel\ControllerInvoker;
use TypePhpSkeleton\Kernel\ExceptionHandler;
use TypePhpSkeleton\Kernel\MiddlewareResolver;
use TypePhpSkeleton\Kernel\Router;
use TypePhpSkeleton\Kernel\StaticFile;

final class AppTest extends TestCase
{
    private string $staticRoot = '';

    protected function setUp(): void
    {
        RecordingMiddleware::$log = [];
        $this->staticRoot = sys_get_temp_dir() . '/typephp-kernel-' . bin2hex(random_bytes(4));
        mkdir($this->staticRoot . '/sub', 0777, true);
        file_put_contents($this->staticRoot . '/hello.txt', 'hello-static');
        file_put_contents($this->staticRoot . '/sub/page.html', '<p>sub</p>');
        file_put_contents(dirname($this->staticRoot) . '/secret.txt', 'secret');
    }

    protected function tearDown(): void
    {
        @unlink(dirname($this->staticRoot) . '/secret.txt');
        @unlink($this->staticRoot . '/hello.txt');
        @unlink($this->staticRoot . '/sub/page.html');
        @rmdir($this->staticRoot . '/sub');
        @rmdir($this->staticRoot);
    }

    /**
     * @param array<int, string> $global
     * @param array<string, array<int, string>> $controller
     * @param array<string, array<int, string>> $route
     * @param array<string, array<int, string>> $method
     */
    private function app(
        array $global = [],
        array $controller = [],
        array $route = [],
        array $method = [],
        array $preRouting = [],
        bool $debug = false,
        bool $withFallback = false,
    ): App {
        $routes = [
            'GET /plain' => [FixtureController::class, 'plain'],
            'GET /html' => [FixtureController::class, 'html'],
            'GET /mw' => [FixtureController::class, 'ok'],
            'GET /typed/{id:\d+}[/{name}]' => [FixtureController::class, 'typed'],
            'GET /boom' => [FixtureController::class, 'boom'],
        ];
        $router = Router::fromRoutes($routes, $route);
        if ($withFallback) {
            $router->collector()->fallback([FixtureController::class, 'ok']);
        }
        return new App(
            router: $router,
            resolver: new MiddlewareResolver(),
            invoker: new ControllerInvoker([FixtureController::class => new FixtureController()]),
            static: new StaticFile($this->staticRoot),
            exceptions: new ExceptionHandler($debug),
            globalMiddleware: $global,
            controllerMiddleware: $controller,
            methodMiddleware: $method,
            preRoutingMiddleware: $preRouting,
        );
    }

    public function testMiddlewareOrderIsGlobalControllerRouteMethod(): void
    {
        $app = $this->app(
            global: [GlobalMiddleware::class],
            controller: [FixtureController::class => [ControllerMiddleware::class]],
            route: ['GET /mw' => [RouteMiddleware::class]],
            method: [FixtureController::class . '::ok' => [MethodMiddleware::class]],
        );

        $response = $app->handle(new Request('GET', '/mw'));

        self::assertSame(200, $response->status);
        self::assertSame([
            'global:in',
            'controller:in',
            'route:in',
            'method:in',
            'method:out',
            'route:out',
            'controller:out',
            'global:out',
        ], RecordingMiddleware::$log);
    }

    public function testMiddlewareCanShortCircuit(): void
    {
        $app = $this->app(global: [ShortCircuitMiddleware::class]);
        $response = $app->handle(new Request('GET', '/plain'));

        self::assertSame(403, $response->status);
        self::assertSame([], RecordingMiddleware::$log);
    }

    public function testPreRoutingMiddlewareRunsBeforeMethodNotAllowed(): void
    {
        // POST /plain 只有 GET 路由 → 正常是 405；路由前中间件应能接管（CORS 预检正是这个场景）
        $app = $this->app(preRouting: [ShortCircuitMiddleware::class]);
        $response = $app->handle(new Request('POST', '/plain'));

        self::assertSame(403, $response->status);
        self::assertSame([], RecordingMiddleware::$log);
    }

    public function testPreRoutingMiddlewareAlsoSees404(): void
    {
        $app = $this->app(global: [RecordingMiddleware::class], preRouting: [ShortCircuitMiddleware::class]);

        $response = $app->handle(new Request('GET', '/nope'));

        self::assertSame(403, $response->status, '路由前中间件先于 404 返回');
        self::assertSame([], RecordingMiddleware::$log, '全局中间件仍然不该跑');
    }

    public function testWithoutPreRouting404StillBypassesMiddleware(): void
    {
        $app = $this->app();
        self::assertSame(404, $app->handle(new Request('GET', '/nope'))->status);
    }

    public function test404DoesNotRunMiddleware(): void
    {
        $app = $this->app(global: [GlobalMiddleware::class]);
        $response = $app->handle(new Request('GET', '/nope'));

        self::assertSame(404, $response->status);
        self::assertSame([], RecordingMiddleware::$log);
    }

    public function testFallbackRunsAndKeeps404Status(): void
    {
        $app = $this->app(withFallback: true);
        $response = $app->handle(new Request('GET', '/nope'));

        self::assertSame(404, $response->status);
        self::assertStringContainsString('"reached":true', $response->body);
    }

    public function testArrayReturnIsJsonAndStringReturnIsHtml(): void
    {
        $app = $this->app();

        $json = $app->handle(new Request('GET', '/plain'));
        self::assertSame(200, $json->status);
        self::assertSame('application/json; charset=utf-8', $json->headers['Content-Type']);
        self::assertStringContainsString('"ok":1', $json->body);

        $html = $app->handle(new Request('GET', '/html'));
        self::assertSame('text/html; charset=utf-8', $html->headers['Content-Type']);
        self::assertSame('<h1>fixture</h1>', $html->body);
    }

    public function testRouteParametersAreInjectedAndCast(): void
    {
        $app = $this->app();

        $withOptional = $app->handle(new Request('GET', '/typed/42'));
        self::assertSame(200, $withOptional->status);
        $data = json_decode($withOptional->body, true);
        self::assertIsArray($data);
        self::assertSame(42, $data['data']['id']);
        self::assertSame('integer', $data['data']['id_type']);
        self::assertSame('anonymous', $data['data']['name']);

        $withName = $app->handle(new Request('GET', '/typed/7/bob'));
        $data = json_decode($withName->body, true);
        self::assertSame('bob', $data['data']['name']);
    }

    public function testConstraintMismatchIs404(): void
    {
        $app = $this->app();
        self::assertSame(404, $app->handle(new Request('GET', '/typed/abc'))->status);
    }

    public function testExceptionIsMaskedWhenDebugOff(): void
    {
        $app = $this->app(debug: false);
        $response = $app->handle(new Request('GET', '/boom'));

        self::assertSame(500, $response->status);
        self::assertStringNotContainsString('kaboom', $response->body);
        self::assertStringContainsString('internal server error', $response->body);
    }

    public function testExceptionDetailsAreExposedWhenDebugOn(): void
    {
        $app = $this->app(debug: true);
        $response = $app->handle(new Request('GET', '/boom'));

        self::assertSame(500, $response->status);
        self::assertStringContainsString('kaboom', $response->body);
        self::assertStringContainsString('RuntimeException', $response->body);
    }

    public function testStaticFileIsServedAndSupports304(): void
    {
        $app = $this->app();

        $first = $app->handle(new Request('GET', '/hello.txt'));
        self::assertSame(200, $first->status);
        // 零拷贝：body 为空，文件交给写出层 sendfile；内容正确性由「路径 + 大小」保证
        self::assertSame('', $first->body);
        self::assertNotNull($first->file);
        self::assertSame('hello-static', file_get_contents($first->file));
        self::assertSame('text/plain; charset=utf-8', $first->headers['Content-Type']);
        $etag = $first->headers['ETag'];

        $second = $app->handle(new Request('GET', '/hello.txt', headers: ['if-none-match' => $etag]));
        self::assertSame(304, $second->status);
        self::assertSame('', $second->body);
        self::assertNull($second->file);

        $nested = $app->handle(new Request('GET', '/sub/page.html'));
        self::assertSame(200, $nested->status);
        self::assertSame('text/html; charset=utf-8', $nested->headers['Content-Type']);
        self::assertNotNull($nested->file);
    }

    public function testStaticFileBlocksPathTraversal(): void
    {
        $app = $this->app();

        self::assertSame(404, $app->handle(new Request('GET', '/../secret.txt'))->status);
        self::assertSame(404, $app->handle(new Request('GET', '/sub/../../secret.txt'))->status);
        self::assertSame(404, $app->handle(new Request('GET', '/%2e%2e/secret.txt'))->status);
        self::assertSame(404, $app->handle(new Request('GET', '/sub\\..\\secret.txt'))->status);
    }

    public function testStaticHeadReturnsHeadersWithoutBody(): void
    {
        $app = $this->app();
        $response = $app->handle(new Request('HEAD', '/hello.txt'));

        self::assertSame(200, $response->status);
        self::assertSame('', $response->body);
        self::assertSame('12', $response->headers['Content-Length']);
    }

    public function testStaticMissFallsThroughToRouter(): void
    {
        $app = $this->app();
        // 不存在的静态文件 → 交回路由 → 命中 /plain
        self::assertSame(200, $app->handle(new Request('GET', '/plain'))->status);
        self::assertSame(404, $app->handle(new Request('GET', '/missing.css'))->status);
    }

    /**
     * 已知取舍：静态直出只处理「末段带扩展名」的路径（快速排除 API 路由，省掉 realpath+stat）。
     * 无扩展名的静态文件不会被直出，需要显式注册路由。
     */
    public function testExtensionlessFileIsNotServedDirectly(): void
    {
        file_put_contents($this->staticRoot . '/noext', 'raw');
        $app = $this->app();

        self::assertSame(404, $app->handle(new Request('GET', '/noext'))->status);
        self::assertTrue(StaticFile::looksLikeFile('/a/b.txt'));
        self::assertFalse(StaticFile::looksLikeFile('/api/test/random'));
        self::assertFalse(StaticFile::looksLikeFile('/a/.hidden'));

        @unlink($this->staticRoot . '/noext');
    }

    public function testMiddlewareInstanceIsReusedAcrossRequests(): void
    {
        $resolver = new MiddlewareResolver();
        $app = new App(
            router: Router::fromRoutes(['GET /plain' => [FixtureController::class, 'plain']]),
            resolver: $resolver,
            invoker: new ControllerInvoker([FixtureController::class => new FixtureController()]),
            static: new StaticFile($this->staticRoot),
            exceptions: new ExceptionHandler(false),
            globalMiddleware: [GlobalMiddleware::class],
        );

        $app->handle(new Request('GET', '/plain'));
        $app->handle(new Request('GET', '/plain'));

        self::assertSame(1, $resolver->count());
    }
}
