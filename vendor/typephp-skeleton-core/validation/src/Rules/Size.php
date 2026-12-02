<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 精确长度：`size:6`（字符串按字符数，数组按元素数，数字按数值）。
 */
final class Size implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        $size = (float) ($params[0] ?? 0);
        if (is_numeric($value)) {
            return (float) $value === $size;
        }
        if (is_string($value)) {
            return mb_strlen($value) === (int) $size;
        }
        if (is_array($value)) {
            return count($value) === (int) $size;
        }

        return false;
    }

    public function message(): string
    {
        return ':attribute 长度必须为 :param';
    }
}
