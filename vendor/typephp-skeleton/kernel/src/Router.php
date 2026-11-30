<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

/**
 * 路由器：精确路径 → [类, 方法] 静态映射。
 *
 * 设计约束（TypePHP 兼容）：
 * - 路由表来自 config\Route（强类型常量），不用配置文件 return（顶层可执行语句不可编译）；
 * - 目标统一为「类::静态方法(Request): Response」或「实例方法」，动态分派走 Zend 回退，
 *   量小不构成瓶颈；后续如需极致性能可加编译期路由注册 Attribute。
 */
final class Router
{
    /** @var array<string, array{class-string, string}> */
    private array $routes = [];

    public static function make(): self
    {
        $router = new self();
        foreach (\Config\Route::map() as $path => $handler) {
            $router->routes[$path] = $handler;
        }
        return $router;
    }

    public function dispatch(Request $request): Response
    {
        $key = $request->method . ' ' . $request->path;
        $handler = $this->routes[$key] ?? null;
        if ($handler === null) {
            return Response::error('not found: ' . $request->path, 404);
        }
        [$class, $method] = $handler;
        $controller = new $class();
        return $controller->{$method}($request);
    }
}
