<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation;

use TypePhpSkeleton\Validation\Exception\ValidationException;

/**
 * 校验器（C4）：一次性对着「数据 + 规则表」跑完，失败抛 `ValidationException`。
 *
 * 语义（对齐 webman/validation 的常用子集）：
 * - 规则串 `'required|string|min:2'` 或数组 `['required', 'min:2']` 两种写法等价；
 * - `nullable`：值为 null 时跳过后续规则；`sometimes`：字段不存在时整条跳过；
 * - 非 `required` 字段缺失即跳过，不会因为「没传」报类型错；
 * - **每个字段只报第一条错误**，接口回一句就够；要全量错误自己按规则逐条跑；
 * - 字段支持点号路径（`user.name`），出参按点号路径写回。
 *
 * 不支持通配符 `items.*.name`（C4 先做单层，需要时按数组循环调用）。
 */
final class Validator
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, string|array<int, string>> $rules
     * @param array<string, string> $messages 自定义文案：`field.rule` 或 `rule`
     * @param array<string, string> $attributes 字段显示名：`email` => `邮箱`
     */
    public function __construct(
        private readonly array $data,
        private readonly array $rules,
        private readonly array $messages = [],
        private readonly array $attributes = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string|array<int, string>> $rules
     * @param array<string, string> $messages
     * @param array<string, string> $attributes
     */
    public static function make(array $data, array $rules, array $messages = [], array $attributes = []): self
    {
        return new self($data, $rules, $messages, $attributes);
    }

    /**
     * 校验并返回「只含已通过字段」的子集（未出现在规则表里的字段一律丢弃）。
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(): array
    {
        $errors = $this->errors();
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $validated = [];
        foreach ($this->rules as $field => $_) {
            if (Arr::has($this->data, $field)) {
                $validated = Arr::set($validated, $field, Arr::get($this->data, $field));
            }
        }

        return $validated;
    }

    /** 只判真假，不抛异常 */
    public function passes(): bool
    {
        return $this->errors() === [];
    }

    /**
     * @return array<string, array<int, string>> 字段 → 文案（每字段最多一条）
     */
    public function errors(): array
    {
        $errors = [];

        foreach ($this->rules as $field => $definition) {
            $value = Arr::get($this->data, $field);
            $present = Arr::has($this->data, $field);
            $names = $this->normalize($definition);

            if (in_array('sometimes', $names, true) && !$present) {
                continue;
            }
            if (in_array('nullable', $names, true) && $value === null) {
                continue;
            }

            foreach ($names as $item) {
                if ($item === 'sometimes' || $item === 'nullable') {
                    continue;
                }

                $parsed = RuleRegistry::parse($item);
                $name = $parsed['name'];
                $params = $parsed['params'];

                if ($name !== 'required' && !$present) {
                    break;
                }

                if ($parsed['rule']->passes($value, $params, $this->data, $field)) {
                    continue;
                }

                $errors[$field] = [$this->message($field, $name, $params, $parsed['rule']->message())];

                // required 失败后，后续类型/长度规则没有意义
                break;
            }
        }

        return $errors;
    }

    /**
     * 规则定义可能是字符串（`required|string`）或数组（`['required', 'min:2']`）。
     *
     * 参数标 `mixed` 而不是 `string|array`：AOT 对联合类型的调用分派不稳，
     * 实测传 string 会报 `parameter 1 must be array, got string`（2026-12-02）。
     *
     * @return array<int, string>
     */
    private function normalize(mixed $definition): array
    {
        if (is_array($definition)) {
            /** @var array<int, string> $definition */
            return $definition;
        }
        if (!is_string($definition)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode('|', $definition)), static fn (string $s): bool => $s !== ''));
    }

    /** @param array<int, string> $params */
    private function message(string $field, string $rule, array $params, string $template): string
    {
        $custom = $this->messages[$field . '.' . $rule] ?? $this->messages[$rule] ?? null;
        $template = $custom ?? $template;

        return str_replace(
            [':attribute', ':param'],
            [$this->attributes[$field] ?? $field, implode(',', $params)],
            $template
        );
    }
}
