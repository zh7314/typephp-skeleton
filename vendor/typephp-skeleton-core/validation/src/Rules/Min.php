<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 长度 / 数值 / 元素个数下限。
 *
 * 语义对齐 Laravel：数字比较数值，字符串比较 `mb_strlen`，数组比较元素个数。
 */
final class Min implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        $min = (float) ($params[0] ?? 0);
        // 数字串按数值比（与 Laravel 一致）；否则 "200" 会按长度 3 通过 between:1,120
        if (is_numeric($value)) {
            return (float) $value >= $min;
        }
        if (is_string($value)) {
            return mb_strlen($value) >= $min;
        }
        if (is_array($value)) {
            return count($value) >= $min;
        }

        return false;
    }

    public function message(): string
    {
        return ':attribute 不能少于 :param';
    }
}
