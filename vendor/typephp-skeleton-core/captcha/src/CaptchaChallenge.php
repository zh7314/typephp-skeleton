<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Captcha;

/**
 * 一次验证码挑战（C7）。
 *
 * `answer` 默认 `null`：只在调试/自检显式开启时回填，正常响应里绝不能带答案。
 */
final readonly class CaptchaChallenge
{
    public function __construct(
        public string $key,
        public string $type,
        public string $svg,
        public int $expiresIn,
        public ?string $answer = null,
    ) {
    }

    /** @return array{key: string, type: string, svg: string, expires_in: int, answer?: string} */
    public function toArray(): array
    {
        $payload = [
            'key' => $this->key,
            'type' => $this->type,
            'svg' => $this->svg,
            'expires_in' => $this->expiresIn,
        ];
        if ($this->answer !== null) {
            $payload['answer'] = $this->answer;
        }

        return $payload;
    }
}
