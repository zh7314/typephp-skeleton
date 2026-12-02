<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 字符串类型（不隐式转换：`123` 不是 string）。
 */
final class StringType implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        return is_string($value);
    }

    public function message(): string
    {
        return ':attribute 必须是字符串';
    }
}
