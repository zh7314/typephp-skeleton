<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 中间件链上的一节：`__invoke` 让对象自身满足 `callable`，从而不需要递归闭包。
 *
 * 为什么不用 `fn($req) => $mw->process($req, $next)`：TypePHP 对「闭包捕获 + 递归」支持有限，
 * 用对象持有「剩余中间件 + 下标」是等价的，但完全静态可编译。
 */
final class NextHandler
{
    /**
     * @param array<int, MiddlewareInterface> $middlewares
     * @param callable $core 链尾（真正调控制器的那一步）
     */
    public function __construct(
        private readonly array $middlewares,
        private readonly int $index,
        private readonly mixed $core,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if ($this->index >= count($this->middlewares)) {
            $core = $this->core;
            return $core($request);
        }
        $middleware = $this->middlewares[$this->index];
        return $middleware->process($request, new self($this->middlewares, $this->index + 1, $this->core));
    }
}
