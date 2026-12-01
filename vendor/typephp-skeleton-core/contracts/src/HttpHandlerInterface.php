<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 请求处理器契约：server 包只认这个接口，不认识路由、中间件、控制器。
 *
 * kernel 负责装配（Router / App 管道），server 只负责「收请求 → 交给它 → 写回响应」。
 */
interface HttpHandlerInterface
{
    public function handle(Request $request): Response;
}
