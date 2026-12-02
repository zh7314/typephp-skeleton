<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Exception;

use RuntimeException;

/**
 * 校验失败：携带「字段 → 多条文案」，供接口层直接输出。
 */
final class ValidationException extends RuntimeException
{
    /** @param array<string, array<int, string>> $errors */
    public function __construct(
        private readonly array $errors,
        string $message = '数据校验失败',
    ) {
        parent::__construct($message);
    }

    /** @return array<string, array<int, string>> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** 第一条错误文案（接口只回一句时用） */
    public function first(): string
    {
        foreach ($this->errors as $messages) {
            if ($messages !== []) {
                return $messages[0];
            }
        }

        return $this->getMessage();
    }
}
