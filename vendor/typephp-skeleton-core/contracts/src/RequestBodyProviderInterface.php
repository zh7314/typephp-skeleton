<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 惰性请求体来源（契约层，不依赖 Swoole）。
 *
 * 存在的理由：`rawContent()` 是一次**整包拷贝**——10MB 的上传请求会变成 10MB 的 PHP 字符串，
 * 而绝大多数请求（GET、只读 `post`/`files` 的表单、只读 query 的接口）根本用不到原始体。
 * 把「取体」推迟到真正调用 `Request::body()` 的那一刻，可以省掉这次拷贝；
 * 真用到了也只拷一次（实现方缓存）。
 *
 * 实现方在 http 包（`SwooleRequestBody`），契约层只认这个接口。
 */
interface RequestBodyProviderInterface
{
    /** 原始请求体；实现方必须自己缓存，允许多次调用 */
    public function body(): string;
}
