<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 枚举：`in:draft,published`。用严格比较，`"1"` 不会命中 `1`。
 */
final class In implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        $haystack = array_map(static fn (string $item): string => trim($item), $params);
        if (is_scalar($value)) {
            return in_array((string) $value, $haystack, true);
        }

        return false;
    }

    public function message(): string
    {
        return ':attribute 只能是 :param 之一';
    }
}
