<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Captcha;

/**
 * 校验结果（C7）。
 *
 * `reason` 是给日志和前端提示用的粗粒度原因，不暴露答案：
 * - `ok`                 通过（此时状态已删除）
 * - `mismatch`           答错，还有剩余次数
 * - `attempts_exhausted` 答错次数用尽，状态已删除
 * - `expired`            过期，状态已删除
 * - `not_found_or_used`  键不存在，或已被用过（重放会走到这里）
 */
final readonly class CaptchaVerdict
{
    public function __construct(
        public bool $valid,
        public string $reason,
        public int $remainingAttempts,
    ) {
    }

    /** @return array{valid: bool, reason: string, remaining_attempts: int} */
    public function toArray(): array
    {
        return [
            'valid' => $this->valid,
            'reason' => $this->reason,
            'remaining_attempts' => $this->remainingAttempts,
        ];
    }
}
