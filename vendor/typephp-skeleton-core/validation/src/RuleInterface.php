<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation;

/**
 * 单条校验规则（C4）。
 *
 * 约定：
 * - `passes()` 只判断，不改数据、不抛异常；
 * - `message()` 返回含 `:attribute` / `:param` 占位符的模板，由 `Validator` 统一替换；
 * - 规则参数（`min:3` 里的 `3`）以字符串数组传入，需要数字时自行 `(int)` / `(float)`。
 */
interface RuleInterface
{
    /**
     * @param array<int, string> $params 规则参数（冒号后用逗号分隔）
     * @param array<string, mixed> $data 全量待校验数据（`same`/`confirmed` 等跨字段规则要用）
     */
    public function passes(mixed $value, array $params, array $data, string $field): bool;

    /** 失败时的默认文案模板 */
    public function message(): string;
}
