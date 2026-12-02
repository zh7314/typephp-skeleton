<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Rules;

use TypePhpSkeleton\Validation\RuleInterface;

/**
 * URL（要求带 scheme 和 host）。
 */
final class Url implements RuleInterface
{
    public function passes(mixed $value, array $params, array $data, string $field): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $host = parse_url($value, PHP_URL_HOST);

        return is_string($host) && $host !== '';
    }

    public function message(): string
    {
        return ':attribute 不是合法 URL';
    }
}
