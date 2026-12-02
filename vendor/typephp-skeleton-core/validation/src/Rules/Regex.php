<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 正则：`regex:/^[a-z0-9_]+$/i`（冒号后的整段都算模式，不按逗号切）。
 */
final class Regex implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        $pattern = $params[0] ?? '';
        if (!is_string($value) || $pattern === '') {
            return false;
        }

        return preg_match($pattern, $value) === 1;
    }

    public function message(): string
    {
        return ':attribute 格式不正确';
    }
}
