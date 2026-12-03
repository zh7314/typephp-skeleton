<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http;

use TypePhpSkeleton\Contracts\RequestBodyProviderInterface;

/**
 * Swoole 请求体的惰性来源（`RequestBodyProviderInterface` 的实现）。
 *
 * `rawContent()` 是整包拷贝：请求越大，白白付出的内存越多，而多数请求根本用不到原始体。
 * 这里把 `$raw` 先攥着，等 `Request::body()` 真被调用时才取，取到的字符串自己缓存一份
 * （Swoole 的 `rawContent()` 本身也缓存，但那是 Swoole 侧对象，生命周期跟着 `$raw` 走）。
 *
 * 用对象而不是闭包：TypePHP AOT 对闭包捕获的支持有限（见 `MiddlewareChain` 的注释），
 * 且对象能被静态编译进来，AOT 更稳。
 */
final class SwooleRequestBody implements RequestBodyProviderInterface
{
    private ?string $body = null;

    public function __construct(private readonly \Swoole\Http\Request $raw)
    {
    }

    public function body(): string
    {
        if ($this->body !== null) {
            return $this->body;
        }

        $raw = $this->raw->rawContent();

        return $this->body = is_string($raw) ? $raw : '';
    }
}
