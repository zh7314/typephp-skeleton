<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 整数（接受 `"12"` 这种表单里的数字串，拒绝 `"12.5"` / `"1e3"`）。
 */
final class IntegerType implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        if (is_int($value)) {
            return true;
        }

        return is_string($value) && preg_match('/^-?\d+$/', $value) === 1;
    }

    public function message(): string
    {
        return ':attribute 必须是整数';
    }
}
