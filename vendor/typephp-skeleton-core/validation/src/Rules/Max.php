<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 长度 / 数值 / 元素个数上限（语义同 `Min`）。
 */
final class Max implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        $max = (float) ($params[0] ?? 0);
        if (is_numeric($value)) {
            return (float) $value <= $max;
        }
        if (is_string($value)) {
            return mb_strlen($value) <= $max;
        }
        if (is_array($value)) {
            return count($value) <= $max;
        }

        return false;
    }

    public function message(): string
    {
        return ':attribute 不能多于 :param';
    }
}
