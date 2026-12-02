<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 数字（int / float / 数字串）。
 */
final class Numeric implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));
    }

    public function message(): string
    {
        return ':attribute 必须是数字';
    }
}
