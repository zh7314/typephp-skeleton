<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route;

/**
 * 分发结果（值对象）。三种状态：
 * - `STATUS_FOUND`：命中，`route` 非空、`params` 为路径变量
 * - `STATUS_NOT_FOUND`：未命中；若注册过 fallback，`route` 为 fallback 路由、`status` 仍是 404
 * - `STATUS_METHOD_NOT_ALLOWED`：路径存在但方法不允许，`allowed` 为可用方法（用于 `Allow` 头）
 */
final class DispatchResult
{
    public const STATUS_FOUND = 200;
    public const STATUS_NOT_FOUND = 404;
    public const STATUS_METHOD_NOT_ALLOWED = 405;

    /**
     * @param array<string, string> $params
     * @param array<int, string> $allowed
     */
    public function __construct(
        public readonly int $status,
        public readonly ?Route $route,
        public readonly array $params = [],
        public readonly array $allowed = [],
    ) {
    }

    public function isFound(): bool
    {
        return $this->status === self::STATUS_FOUND;
    }

    public function isMethodNotAllowed(): bool
    {
        return $this->status === self::STATUS_METHOD_NOT_ALLOWED;
    }

    public function isNotFound(): bool
    {
        return $this->status === self::STATUS_NOT_FOUND;
    }

    public function param(string $name, string $default = ''): string
    {
        return $this->params[$name] ?? $default;
    }
}
