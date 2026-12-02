<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 必填：null / 空串 / 空白串 / 空数组都算缺失；`0` 与 `false` 算有值。
 */
final class Required implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            return trim($value) !== '';
        }
        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }

    public function message(): string
    {
        return ':attribute 不能为空';
    }
}
