<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\HttpHandlerInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 把 App 管道包装成 server 包认识的 HttpHandlerInterface。
 *
 * A5 起中间件、静态文件、异常处理全部在 `App::handle()` 内部完成，server 侧只拿最终 Response。
 */
final class RouterHandler implements HttpHandlerInterface
{
    public function __construct(private readonly App $app)
    {
    }

    public static function make(): self
    {
        return new self(App::create());
    }

    public function handle(Request $request): Response
    {
        return $this->app->handle($request);
    }
}
