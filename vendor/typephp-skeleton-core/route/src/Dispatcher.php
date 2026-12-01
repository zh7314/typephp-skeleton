<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route;

/**
 * 路由器分发：静态精确索引优先 → 动态路由按注册顺序 → 405（带 Allow）→ fallback/404。
 *
 * 性能取向（压测口径见 docs/压测工具与结果.md）：
 * - 静态路由不跑正则，直接两次数组查找（method 表 + path 表）；
 * - `HEAD` 未单独注册时回落到 `GET`（Swoole 侧不裁剪响应体，由 A5 的 ResponseWriter 处理）；
 * - 路径末尾多余的 `/` 会被归一化，避免 `/user/` 与 `/user` 行为不一致。
 */
final class Dispatcher
{
    public function __construct(private readonly RouteCollector $collector)
    {
    }

    public function dispatch(string $method, string $path): DispatchResult
    {
        $upper = strtoupper($method);
        $normalized = self::normalizePath($path);
        $index = $this->collector->staticIndex();

        $route = $this->staticRoute($index, $upper, $normalized);
        if ($route !== null) {
            return new DispatchResult(DispatchResult::STATUS_FOUND, $route, [], []);
        }
        if ($upper === 'HEAD') {
            $route = $this->staticRoute($index, 'GET', $normalized);
            if ($route !== null) {
                return new DispatchResult(DispatchResult::STATUS_FOUND, $route, [], []);
            }
        }

        $allowed = $this->staticAllowedMethods($index, $normalized);

        $candidates = $this->collector->dynamicCandidates(self::firstSegment($normalized));

        foreach ($candidates as $candidate) {
            if ($candidate->static) {
                continue;
            }
            $matched = [];
            if (preg_match($candidate->regex, $normalized, $matched) !== 1) {
                continue;
            }
            $params = [];
            $count = count($candidate->variables);
            for ($i = 0; $i < $count; $i++) {
                $value = $matched[$i + 1] ?? '';
                if ($value !== '') {
                    $params[$candidate->variables[$i]] = $value;
                }
            }
            if ($candidate->allows($upper)) {
                return new DispatchResult(DispatchResult::STATUS_FOUND, $candidate, $params, []);
            }
            if ($upper === 'HEAD' && $candidate->allows('GET')) {
                return new DispatchResult(DispatchResult::STATUS_FOUND, $candidate, $params, []);
            }
            foreach ($candidate->allowedMethods() as $allowedMethod) {
                if (!in_array($allowedMethod, $allowed, true)) {
                    $allowed[] = $allowedMethod;
                }
            }
        }

        if ($allowed !== []) {
            return new DispatchResult(
                DispatchResult::STATUS_METHOD_NOT_ALLOWED,
                null,
                [],
                self::sortMethods($allowed),
            );
        }

        $fallback = $this->collector->fallbackRoute();
        if ($fallback !== null) {
            return new DispatchResult(
                DispatchResult::STATUS_NOT_FOUND,
                $fallback,
                ['path' => ltrim($normalized, '/')],
                [],
            );
        }

        return new DispatchResult(DispatchResult::STATUS_NOT_FOUND, null, [], []);
    }

    /**
     * @param array<string, array<string, int>> $index
     */
    private function staticRoute(array $index, string $method, string $path): ?Route
    {
        if (isset($index[$method][$path])) {
            $route = $this->collector->routeByIndex($index[$method][$path]);
            if ($route !== null) {
                return $route;
            }
        }
        if (isset($index['*'][$path])) {
            return $this->collector->routeByIndex($index['*'][$path]);
        }
        return null;
    }

    /**
     * @param array<string, array<string, int>> $index
     * @return array<int, string>
     */
    private function staticAllowedMethods(array $index, string $path): array
    {
        $allowed = [];
        foreach ($index as $method => $paths) {
            if (!isset($paths[$path])) {
                continue;
            }
            $route = $this->collector->routeByIndex($paths[$path]);
            if ($route === null) {
                continue;
            }
            foreach ($route->allowedMethods() as $allowedMethod) {
                if (!in_array($allowedMethod, $allowed, true)) {
                    $allowed[] = $allowedMethod;
                }
            }
        }
        return $allowed;
    }

    public static function normalizePath(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }
        $trimmed = rtrim($path, '/');
        if ($trimmed === '') {
            return '/';
        }
        if ($trimmed[0] !== '/') {
            $trimmed = '/' . $trimmed;
        }
        return $trimmed;
    }

    /** 取路径首段（用于动态路由分桶） */
    private static function firstSegment(string $path): string
    {
        $trimmed = ltrim($path, '/');
        if ($trimmed === '') {
            return '';
        }
        $slash = strpos($trimmed, '/');
        return $slash === false ? $trimmed : substr($trimmed, 0, $slash);
    }

    /**
     * @param array<int, string> $methods
     * @return array<int, string>
     */
    private static function sortMethods(array $methods): array
    {
        $order = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
        $sorted = [];
        foreach ($order as $method) {
            if (in_array($method, $methods, true)) {
                $sorted[] = $method;
            }
        }
        return $sorted;
    }
}
