<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 中间件链的链尾：`__invoke` → 调控制器 → 归一化返回值。
 *
 * `forceStatus > 0` 时强制改写状态码（fallback 用它把控制器返回的 200 变回 404）。
 */
final class ControllerCore
{
    /**
     * @param array<int, mixed> $handler
     * @param array<string, string> $params
     */
    public function __construct(
        private readonly ControllerInvoker $invoker,
        private readonly array $handler,
        private readonly array $params = [],
        private readonly int $forceStatus = 0,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $response = $this->invoker->invoke($this->handler, $request, $this->params);
        if ($this->forceStatus > 0) {
            return $response->withStatus($this->forceStatus);
        }
        return $response;
    }
}
