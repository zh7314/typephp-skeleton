<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\Arr;
use TypePhpSkeleton\Validation\RuleInterface;

/**
 * 与另一字段相同：`same:password`。
 */
final class Same implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        $other = $params[0] ?? '';

        return $other !== '' && Arr::has($data, $other) && Arr::get($data, $other) === $value;
    }

    public function message(): string
    {
        return ':attribute 必须与 :param 相同';
    }
}
