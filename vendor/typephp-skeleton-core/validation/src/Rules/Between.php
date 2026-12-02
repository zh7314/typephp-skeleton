<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 区间：`between:1,10`（数字比数值，字符串比长度，数组比元素个数）。
 */
final class Between implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        $min = (float) ($params[0] ?? 0);
        $max = (float) ($params[1] ?? 0);
        if (is_numeric($value)) {
            return (float) $value >= $min && (float) $value <= $max;
        }
        if (is_string($value)) {
            $length = mb_strlen($value);

            return $length >= $min && $length <= $max;
        }
        if (is_array($value)) {
            $count = count($value);

            return $count >= $min && $count <= $max;
        }

        return false;
    }

    public function message(): string
    {
        return ':attribute 必须在 :param 之间';
    }
}
