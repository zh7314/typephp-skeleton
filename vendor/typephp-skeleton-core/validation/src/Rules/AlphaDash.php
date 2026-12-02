<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 字母/数字/下划线/短横线：`alpha_dash`。
 */
final class AlphaDash implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]+$/', $value) === 1;
    }

    public function message(): string
    {
        return ':attribute 只能包含字母、数字、下划线和短横线';
    }
}
