<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Exception;

use RuntimeException;

/**
 * `findOrFail()` 找不到记录时抛这个，便于上层单独捕获后映射成 404。
 */
final class ModelNotFoundException extends RuntimeException
{
    public static function forKey(string $model, string $key, mixed $value): self
    {
        return new self('记录不存在：' . $model . ' where ' . $key . ' = ' . (string) $value);
    }
}
