<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation;

use TypePhpSkeleton\Validation\Rules\AlphaDash;
use TypePhpSkeleton\Validation\Rules\ArrayType;
use TypePhpSkeleton\Validation\Rules\Between;
use TypePhpSkeleton\Validation\Rules\BooleanType;
use TypePhpSkeleton\Validation\Rules\Confirmed;
use TypePhpSkeleton\Validation\Rules\Date;
use TypePhpSkeleton\Validation\Rules\Email;
use TypePhpSkeleton\Validation\Rules\In;
use TypePhpSkeleton\Validation\Rules\IntegerType;
use TypePhpSkeleton\Validation\Rules\Max;
use TypePhpSkeleton\Validation\Rules\Min;
use TypePhpSkeleton\Validation\Rules\Numeric;
use TypePhpSkeleton\Validation\Rules\Regex;
use TypePhpSkeleton\Validation\Rules\Required;
use TypePhpSkeleton\Validation\Rules\Same;
use TypePhpSkeleton\Validation\Rules\Size;
use TypePhpSkeleton\Validation\Rules\StringType;
use TypePhpSkeleton\Validation\Rules\Url;

/**
 * 规则串解析与实例化：`'required|string|min:3'` → `[name, params, RuleInterface]`。
 *
 * 规则名单是 `match` 里的**字面量**，不做类名拼接——AOT 看不见动态类名（和 cache 不用 `serialize()` 同一个理由）。
 */
final class RuleRegistry
{
    /**
     * @return array{name: string, params: array<int, string>, rule: RuleInterface}
     *
     * @throws Exception\ValidationException 未知规则
     */
    public static function parse(string $definition): array
    {
        $definition = trim($definition);
        $colon = strpos($definition, ':');
        if ($colon === false) {
            $name = $definition;
            $params = [];
        } else {
            $name = substr($definition, 0, $colon);
            $raw = substr($definition, $colon + 1);
            // regex 的模式里可以有逗号（`{1,3}`），整段保留；其余规则按逗号切
            $params = $name === 'regex' ? [$raw] : array_map('trim', explode(',', $raw));
        }

        return ['name' => $name, 'params' => $params, 'rule' => self::make($name)];
    }

    /** @throws Exception\ValidationException */
    public static function make(string $name): RuleInterface
    {
        return match ($name) {
            'required' => new Required(),
            'string' => new StringType(),
            'integer' => new IntegerType(),
            'numeric' => new Numeric(),
            'boolean' => new BooleanType(),
            'array' => new ArrayType(),
            'email' => new Email(),
            'url' => new Url(),
            'min' => new Min(),
            'max' => new Max(),
            'between' => new Between(),
            'in' => new In(),
            'regex' => new Regex(),
            'date' => new Date(),
            'confirmed' => new Confirmed(),
            'same' => new Same(),
            'size' => new Size(),
            'alpha_dash' => new AlphaDash(),
            default => throw new Exception\ValidationException([], '未知校验规则：' . $name),
        };
    }

    /** 供文档/自检枚举 */
    public static function names(): array
    {
        return [
            'required', 'string', 'integer', 'numeric', 'boolean', 'array',
            'email', 'url', 'min', 'max', 'between', 'in', 'regex', 'date',
            'confirmed', 'same', 'size', 'alpha_dash',
        ];
    }
}
