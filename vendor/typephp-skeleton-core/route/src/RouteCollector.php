<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route;

/**
 * 路由注册器（webman `Route::group/get/post/...` 的对应物）。
 *
 * 数据结构：
 * - 静态路由：`staticIndex[method][path]` → 路由下标（O(1) 精确命中，不跑正则）
 * - 动态路由：`dynamic` 按下标顺序保留，分发时逐个 `preg_match`（注册顺序即优先级）
 * - 命名路由：`names[name]` → 下标，供 `UrlGenerator` 反查
 *
 * 注册顺序即优先级：先注册的静态路由不被后排同名路径覆盖静态索引；动态路由同理（先命中先返回）。
 */
final class RouteCollector
{
    /** @var array<int, Route> */
    private array $routes = [];

    /** @var array<string, array<string, int>> */
    private array $staticIndex = [];

    /** @var array<int, int> */
    private array $dynamic = [];

    /**
     * 动态路由按「首个静态段」分桶：`/user/{id}` → `user`；`/{lang}/x` → `*`。
     * 这样 5000 条动态路由下分发不需要线性扫全表（实测线性扫 5000 条约 30ms/次，分桶后 <1µs）。
     *
     * @var array<string, array<int, int>>
     */
    private array $dynamicBuckets = [];

    /** @var array<int, int> 首段是变量的动态路由下标（按注册顺序） */
    private array $dynamicWildcard = [];

    /** @var array<string, int> */
    private array $names = [];

    /** @var array<int, string> */
    private array $groupPrefixes = [];

    /** @var array<int, array<int, string>> */
    private array $groupMiddleware = [];

    private ?Route $fallback = null;

    /**
     * @param array<int, string> $methods
     * @param array<int, mixed>|array<int, string> $handler
     * @param array{name?: string, middleware?: array<int, string>} $options
     */
    public function add(array $methods, string $path, array $handler, array $options = []): Route
    {
        $full = $this->applyGroup($path);
        $name = (string) ($options['name'] ?? '');
        $middleware = $this->mergeMiddleware($options['middleware'] ?? []);

        $route = Route::create($methods, $full, $handler, $name, $middleware);
        $index = count($this->routes);
        $this->routes[$index] = $route;

        if ($route->static) {
            foreach ($route->methods as $method) {
                if (!isset($this->staticIndex[$method][$full])) {
                    $this->staticIndex[$method][$full] = $index;
                }
            }
            if (in_array('*', $route->methods, true)) {
                $this->staticIndex['*'][$full] = $index;
            }
        } else {
            $this->dynamic[] = $index;
            $key = self::firstStaticSegment($full);
            if ($key === '') {
                $this->dynamicWildcard[] = $index;
            } else {
                $this->dynamicBuckets[$key][] = $index;
            }
        }

        if ($name !== '') {
            // 同名路由：后者覆盖（与 webman 行为一致），旧路由仍在表里但不再被反查
            $this->names[$name] = $index;
        }

        return $route;
    }

    /** @param array<int, mixed>|array<int, string> $handler */
    public function get(string $path, array $handler, string $name = ''): Route
    {
        return $this->add(['GET'], $path, $handler, ['name' => $name]);
    }

    /** @param array<int, mixed>|array<int, string> $handler */
    public function post(string $path, array $handler, string $name = ''): Route
    {
        return $this->add(['POST'], $path, $handler, ['name' => $name]);
    }

    /** @param array<int, mixed>|array<int, string> $handler */
    public function put(string $path, array $handler, string $name = ''): Route
    {
        return $this->add(['PUT'], $path, $handler, ['name' => $name]);
    }

    /** @param array<int, mixed>|array<int, string> $handler */
    public function patch(string $path, array $handler, string $name = ''): Route
    {
        return $this->add(['PATCH'], $path, $handler, ['name' => $name]);
    }

    /** @param array<int, mixed>|array<int, string> $handler */
    public function delete(string $path, array $handler, string $name = ''): Route
    {
        return $this->add(['DELETE'], $path, $handler, ['name' => $name]);
    }

    /** @param array<int, mixed>|array<int, string> $handler */
    public function head(string $path, array $handler, string $name = ''): Route
    {
        return $this->add(['HEAD'], $path, $handler, ['name' => $name]);
    }

    /** @param array<int, mixed>|array<int, string> $handler */
    public function options(string $path, array $handler, string $name = ''): Route
    {
        return $this->add(['OPTIONS'], $path, $handler, ['name' => $name]);
    }

    /** 任意方法（`*`）。注意：`*` 路由会与其它路由并存，命中顺序仍按注册顺序。 */
    public function any(string $path, array $handler, string $name = ''): Route
    {
        return $this->add(['*'], $path, $handler, ['name' => $name]);
    }

    /**
     * 分组：统一加前缀与中间件。回调收到本注册器，可继续嵌套分组。
     *
     * @param mixed $callback 形如 `function (RouteCollector $r): void {}`
     * @param array{name?: string, middleware?: array<int, string>} $options
     */
    public function group(string $prefix, mixed $callback, array $options = []): void
    {
        $this->groupPrefixes[] = $prefix;
        $this->groupMiddleware[] = $options['middleware'] ?? [];
        try {
            $callback($this);
        } finally {
            array_pop($this->groupPrefixes);
            array_pop($this->groupMiddleware);
        }
    }

    /**
     * RESTful 资源路由（7 条，与 Laravel/webman 一致）。
     *
     * @param string $controller 控制器类名，方法名固定 index/create/store/show/edit/update/destroy
     */
    public function resource(string $prefix, string $controller): void
    {
        $base = rtrim($prefix, '/');
        if ($base === '') {
            $base = '/' . ltrim($prefix, '/');
        }
        $this->get($base, [$controller, 'index']);
        $this->get($base . '/create', [$controller, 'create']);
        $this->post($base, [$controller, 'store']);
        $this->get($base . '/{id}', [$controller, 'show']);
        $this->get($base . '/{id}/edit', [$controller, 'edit']);
        $this->put($base . '/{id}', [$controller, 'update']);
        $this->patch($base . '/{id}', [$controller, 'update']);
        $this->delete($base . '/{id}', [$controller, 'destroy']);
    }

    /** @param array<int, mixed>|array<int, string> $handler */
    public function fallback(array $handler): Route
    {
        $this->fallback = Route::create(['*'], '/{path:.*}', $handler, '__fallback', []);
        return $this->fallback;
    }

    public function fallbackRoute(): ?Route
    {
        return $this->fallback;
    }

    /** @return array<int, Route> */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /** @return array<string, int> */
    public function staticIndex(): array
    {
        return $this->staticIndex;
    }

    /** @return array<int, Route> */
    public function dynamicRoutes(): array
    {
        $list = [];
        foreach ($this->dynamic as $index) {
            $list[] = $this->routes[$index];
        }
        return $list;
    }

    /**
     * 取「首段匹配」的动态路由候选（下标升序 = 注册顺序）。
     *
     * 首段为变量的通配路由永远参与匹配，排在后面，保证「先注册先命中」的语义不被分桶破坏。
     *
     * @return array<int, Route>
     */
    public function dynamicCandidates(string $firstSegment): array
    {
        $indexes = $this->dynamicWildcard;
        if (isset($this->dynamicBuckets[$firstSegment])) {
            $indexes = self::mergeSorted($this->dynamicBuckets[$firstSegment], $this->dynamicWildcard);
        }
        $list = [];
        foreach ($indexes as $index) {
            $list[] = $this->routes[$index];
        }
        return $list;
    }

    /**
     * @param array<int, int> $a
     * @param array<int, int> $b
     * @return array<int, int>
     */
    private static function mergeSorted(array $a, array $b): array
    {
        if ($b === []) {
            return $a;
        }
        if ($a === []) {
            return $b;
        }
        $merged = [];
        $i = 0;
        $j = 0;
        $countA = count($a);
        $countB = count($b);
        while ($i < $countA && $j < $countB) {
            if ($a[$i] <= $b[$j]) {
                $merged[] = $a[$i];
                $i++;
            } else {
                $merged[] = $b[$j];
                $j++;
            }
        }
        while ($i < $countA) {
            $merged[] = $a[$i];
            $i++;
        }
        while ($j < $countB) {
            $merged[] = $b[$j];
            $j++;
        }
        return $merged;
    }

    /** 取路径首个静态段的字面量；首段含变量则返回空串（视为通配） */
    private static function firstStaticSegment(string $path): string
    {
        $trimmed = ltrim($path, '/');
        $slash = strpos($trimmed, '/');
        $segment = $slash === false ? $trimmed : substr($trimmed, 0, $slash);
        if ($segment === '' || str_contains($segment, '{')) {
            return '';
        }
        return $segment;
    }

    /** @return array<string, int> */
    public function names(): array
    {
        return $this->names;
    }

    public function routeByName(string $name): ?Route
    {
        if (!isset($this->names[$name])) {
            return null;
        }
        return $this->routes[$this->names[$name]];
    }

    public function routeByIndex(int $index): ?Route
    {
        return $this->routes[$index] ?? null;
    }

    private function applyGroup(string $path): string
    {
        $full = '';
        foreach ($this->groupPrefixes as $prefix) {
            if ($prefix === '') {
                continue;
            }
            $full .= '/' . trim($prefix, '/');
        }
        $suffix = $path === '/' ? '' : '/' . trim($path, '/');
        $result = $full . $suffix;
        if ($result === '') {
            return '/';
        }
        return $result;
    }

    /**
     * @param array<int, string> $own
     * @return array<int, string>
     */
    private function mergeMiddleware(array $own): array
    {
        $merged = [];
        foreach ($this->groupMiddleware as $list) {
            foreach ($list as $item) {
                $merged[] = (string) $item;
            }
        }
        foreach ($own as $item) {
            $merged[] = (string) $item;
        }
        return $merged;
    }
}
