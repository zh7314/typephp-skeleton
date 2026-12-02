<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 日期：能被 `strtotime()` 解析即可（`2026-12-02`、`2026-12-02 10:00:00`）。
 */
final class Date implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        if (!is_string($value) || trim($value) === '') {
            return false;
        }

        return strtotime($value) !== false;
    }

    public function message(): string
    {
        return ':attribute 不是合法日期';
    }
}
