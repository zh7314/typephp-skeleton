<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 邮箱（`filter_var` 的 FILTER_VALIDATE_EMAIL）。
 */
final class Email implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function message(): string
    {
        return ':attribute 不是合法邮箱';
    }
}
