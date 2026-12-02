<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\Arr;
use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 两次输入一致：`confirmed` 比较 `<field>_confirmation`（注册/改密场景）。
 */
final class Confirmed implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        $other = $field . '_confirmation';

        return Arr::has($data, $other) && Arr::get($data, $other) === $value;
    }

    public function message(): string
    {
        return ':attribute 与确认值不一致';
    }
}
