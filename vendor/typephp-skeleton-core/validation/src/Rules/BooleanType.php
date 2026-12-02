<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 布尔：接受 true/false、0/1、`"0"`/`"1"`、`"true"`/`"false"`（表单与 JSON 两种来源）。
 */
final class BooleanType implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        return in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true);
    }

    public function message(): string
    {
        return ':attribute 必须是布尔值';
    }
}
