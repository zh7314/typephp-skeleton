<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Route\Dispatcher;
use TypePhpSkeleton\Route\DispatchResult;
use TypePhpSkeleton\Route\RouteCollector;

/**
 * 路由器：把 `Config\Route::map()` 的静态映射转成 route 包的注册表，再用 `Dispatcher` 分发。
 *
 * A4 之前这里只是一张 `"METHOD /path" => handler` 的哈希表，现在多出三种能力：
 * - 动态路由（`/user/{id}`、`{id:\d+}`、可选段），静态路由仍走精确索引；
 * - 405：路径存在但方法不对时回 `Allow` 头，而不是一律 404；
 * - `HEAD` 自动回落到 `GET`。
 *
 * 路由参数注入（`{id}` → 控制器形参）留给 A5 的 `ControllerInvoker`，本类只负责命中与判定。
 */
final class Router
{
    private function __construct(
        private readonly RouteCollector $collector,
        private readonly Dispatcher $dispatcher,
    ) {
    }

    /**
     * 从已经建好的收集器构造（A9 起的正规路径：`Config\Route::routes($collector)`）。
     *
     * @param array<string, array<int, string>> $middleware 键为 `"METHOD /path"`（兼容旧写法；新写法直接在 `add()` 传 options）
     */
    public static function fromCollector(RouteCollector $collector, array $middleware = []): self
    {
        if ($middleware !== []) {
            foreach ($collector->getRoutes() as $route) {
                foreach ($route->methods as $method) {
                    $key = $method . ' ' . $route->path;
                    if (isset($middleware[$key])) {
                        $collector->add([$method], $route->path, $route->handler, ['middleware' => $middleware[$key]]);
                    }
                }
            }
        }

        return new self($collector, new Dispatcher($collector));
    }

    /**
     * @param array<string, array{class-string, string}> $routes 键为 `"METHOD /path"`
     * @param array<string, array<int, string>> $middleware 键为 `"METHOD /path"`，值为中间件类名
     */
    public static function fromRoutes(array $routes, array $middleware = []): self
    {
        $collector = new RouteCollector();
        foreach ($routes as $key => $handler) {
            $space = strpos((string) $key, ' ');
            if ($space === false) {
                continue;
            }
            $method = substr((string) $key, 0, $space);
            $path = substr((string) $key, $space + 1);
            $options = [];
            if (isset($middleware[(string) $key])) {
                $options['middleware'] = $middleware[(string) $key];
            }
            $collector->add([$method], $path, $handler, $options);
        }
        return new self($collector, new Dispatcher($collector));
    }

    /** 按 `Config\Route::routes()` 装配（声明式注册，A9 起） */
    public static function make(): self
    {
        $collector = new RouteCollector();
        \Config\Route::routes($collector);

        return self::fromCollector($collector);
    }

    /** 分发并返回结构化结果（App 管道用这个，需要 405 的 Allow 列表与路由对象） */
    public function resolve(Request $request): DispatchResult
    {
        return $this->dispatcher->dispatch($request->method, $request->path);
    }

    public function dispatch(Request $request): Response
    {
        $result = $this->dispatcher->dispatch($request->method, $request->path);

        if ($result->isFound()) {
            $route = $result->route;
            if ($route === null) {
                return Response::error('route resolved without handler: ' . $request->path, 500);
            }
            $handler = $route->handler;
            if (!isset($handler[0], $handler[1])) {
                return Response::error('invalid route handler: ' . $route->path, 500);
            }
            $class = (string) $handler[0];
            $method = (string) $handler[1];
            $controller = new $class();
            return $controller->{$method}($request);
        }

        if ($result->isMethodNotAllowed()) {
            return Response::error(
                'method not allowed: ' . $request->method . ' ' . $request->path,
                DispatchResult::STATUS_METHOD_NOT_ALLOWED,
            )->withHeader('Allow', implode(', ', $result->allowed));
        }

        if ($result->route !== null) {
            // 注册了 fallback：仍按 404 语义返回，但把请求交给 fallback 处理器
            $handler = $result->route->handler;
            if (isset($handler[0], $handler[1]) && (string) $handler[1] !== '') {
                $class = (string) $handler[0];
                $method = (string) $handler[1];
                $controller = new $class();
                return $controller->{$method}($request);
            }
        }

        return Response::error('not found: ' . $request->path, DispatchResult::STATUS_NOT_FOUND);
    }

    /** @return array<int, \TypePhpSkeleton\Route\Route> */
    public function routes(): array
    {
        return $this->collector->getRoutes();
    }

    public function collector(): RouteCollector
    {
        return $this->collector;
    }

    /** @return array<string, array{class-string, string}> */
    public function all(): array
    {
        $map = [];
        foreach ($this->collector->getRoutes() as $route) {
            $handler = $route->handler;
            if (!isset($handler[0], $handler[1])) {
                continue;
            }
            foreach ($route->methods as $method) {
                $map[$method . ' ' . $route->path] = [(string) $handler[0], (string) $handler[1]];
            }
        }
        return $map;
    }
}
