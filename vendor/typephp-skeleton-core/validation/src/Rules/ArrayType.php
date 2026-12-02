<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 数组类型。
 */
final class ArrayType implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        return is_array($value);
    }

    public function message(): string
    {
        return ':attribute 必须是数组';
    }
}
