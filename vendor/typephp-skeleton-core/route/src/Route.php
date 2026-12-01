<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route;

/**
 * 一条已注册的路由（不可变）。编译产物在注册期算好，分发期只读。
 *
 * handler 统一用数组表示，两种形态：
 * - `[ControllerClass::class, 'method']` —— 走 ControllerInvoker（A5）
 * - `[Closure, '']` / `[$obj, 'method']` —— 直接可调用
 * 之所以不声明 `callable` 类型，是因为 TypePHP 对 callable 声明的 lowering 不完整，统一用 array 保存。
 */
final class Route
{
    /**
     * @param array<int, string> $methods 大写方法名，`*` 表示任意方法
     * @param array<int, string> $variables 路径变量名，顺序与正则捕获组一致
     * @param array<int, string> $middleware 中间件类名（A5 消费）
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $path,
        public readonly array $handler,
        public readonly string $name,
        public readonly array $middleware,
        public readonly string $regex,
        public readonly array $variables,
        public readonly bool $static,
    ) {
    }

    /**
     * @param array<int, string> $methods
     * @param array<int, array<int, mixed>>|array<int, string> $handler
     * @param array<int, string> $middleware
     */
    public static function create(
        array $methods,
        string $path,
        array $handler,
        string $name = '',
        array $middleware = [],
    ): self {
        $compiled = RouteCompiler::compile($path);
        $normalized = [];
        foreach ($methods as $method) {
            $upper = strtoupper((string) $method);
            if (!in_array($upper, $normalized, true)) {
                $normalized[] = $upper;
            }
        }
        if (in_array('*', $normalized, true)) {
            $normalized = ['*'];
        }
        return new self(
            methods: $normalized,
            path: $path,
            handler: $handler,
            name: $name,
            middleware: $middleware,
            regex: (string) $compiled['regex'],
            variables: $compiled['variables'],
            static: (bool) $compiled['static'],
        );
    }

    public function allows(string $method): bool
    {
        if (in_array('*', $this->methods, true)) {
            return true;
        }
        return in_array(strtoupper($method), $this->methods, true);
    }

    /** 405 响应头 `Allow` 用；`*` 视为全部常用方法 */
    public function allowedMethods(): array
    {
        if (in_array('*', $this->methods, true)) {
            return ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];
        }
        $methods = $this->methods;
        if (in_array('GET', $methods, true) && !in_array('HEAD', $methods, true)) {
            $methods[] = 'HEAD';
        }
        return $methods;
    }
}
