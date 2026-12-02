<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Captcha;

use TypePhpSkeleton\Captcha\Exception\CaptchaException;
use TypePhpSkeleton\Contracts\CacheInterface;

/**
 * 验证码服务（C7）：生成挑战 → 存答案 → 一次性校验。
 *
 * 设计边界：
 * - **只依赖 `Contracts\CacheInterface`**，不认识 cache 包的 `FileStore`/`RedisStore`，
 *   换存储、加驱动都不用改这里；
 * - 答案落缓存时带 `expires_at`，校验时自己判过期，不依赖存储的 TTL 语义是否精确；
 * - **一次性**：答对立即删除；答错累计到 `maxAttempts` 也删除。重放只会拿到 `not_found_or_used`；
 * - 生成与校验都是纯 CPU 操作（拼 SVG 字符串），没有 IO 之外的阻塞点。
 */
final class Captcha
{
    /** 默认字符集：剔除 0/O、1/I、5/S、2/Z 这类易混字符 */
    public const DEFAULT_CHARSET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private readonly SvgRenderer $renderer;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly int $length = 4,
        private readonly int $ttl = 120,
        private readonly int $maxAttempts = 3,
        private readonly string $prefix = 'captcha:',
        private readonly string $charset = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ',
        ?SvgRenderer $renderer = null,
        ?\Closure $clock = null,
    ) {
        if ($this->length < 1) {
            throw new CaptchaException('captcha length must be >= 1');
        }
        if ($this->charset === '') {
            throw new CaptchaException('captcha charset must not be empty');
        }
        if ($this->maxAttempts < 1) {
            throw new CaptchaException('captcha max_attempts must be >= 1');
        }
        $this->renderer = $renderer ?? new SvgRenderer();
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * 生成挑战。
     *
     * `$type`：`svg`（字符）或 `arithmetic`（算术）；`$withAnswer` 仅供自检/调试，
     * 正常业务调用必须保持 `false`。
     */
    public function generate(string $type = 'svg', bool $withAnswer = false): CaptchaChallenge
    {
        $key = bin2hex(random_bytes(16));

        switch ($type) {
            case 'svg':
                $code = $this->randomCode();
                $answer = $code;
                $text = $code;
                break;
            case 'arithmetic':
                $a = random_int(1, 9);
                $b = random_int(1, 9);
                $minus = random_int(0, 1) === 1;
                if ($minus && $a < $b) {
                    $tmp = $a;
                    $a = $b;
                    $b = $tmp;
                }
                $answer = (string) ($minus ? $a - $b : $a + $b);
                $text = $a . ($minus ? '-' : '+') . $b . '=?';
                break;
            default:
                throw new CaptchaException('unknown captcha type: ' . $type);
        }

        $this->cache->set($this->prefix . $key, [
            'answer' => $answer,
            'attempts' => 0,
            'expires_at' => ($this->clock)() + $this->ttl,
        ], $this->ttl);

        return new CaptchaChallenge(
            $key,
            $type,
            $this->renderer->render($text),
            $this->ttl,
            $withAnswer ? $answer : null,
        );
    }

    /**
     * 校验并消费。答案大小写不敏感、忽略首尾空白。
     */
    public function verify(string $key, string $input): CaptchaVerdict
    {
        $fullKey = $this->prefix . $key;
        $record = $this->cache->get($fullKey);
        if (!is_array($record) || !isset($record['answer'], $record['expires_at'])) {
            return new CaptchaVerdict(false, 'not_found_or_used', 0);
        }

        $expiresAt = (int) $record['expires_at'];
        if ($expiresAt <= ($this->clock)()) {
            $this->cache->delete($fullKey);

            return new CaptchaVerdict(false, 'expired', 0);
        }

        $attempts = (int) ($record['attempts'] ?? 0) + 1;
        if (hash_equals((string) $record['answer'], $this->normalize($input))) {
            $this->cache->delete($fullKey);

            return new CaptchaVerdict(true, 'ok', 0);
        }

        if ($attempts >= $this->maxAttempts) {
            $this->cache->delete($fullKey);

            return new CaptchaVerdict(false, 'attempts_exhausted', 0);
        }

        $record['attempts'] = $attempts;
        $this->cache->set($fullKey, $record, max(1, $expiresAt - ($this->clock)()));

        return new CaptchaVerdict(false, 'mismatch', $this->maxAttempts - $attempts);
    }

    /** 主动作废（用户点「换一张」时调用，避免旧键堆积到 TTL） */
    public function discard(string $key): void
    {
        $this->cache->delete($this->prefix . $key);
    }

    public function ttl(): int
    {
        return $this->ttl;
    }

    public function maxAttempts(): int
    {
        return $this->maxAttempts;
    }

    public function renderer(): SvgRenderer
    {
        return $this->renderer;
    }

    private function normalize(string $input): string
    {
        return strtoupper(trim($input));
    }

    private function randomCode(): string
    {
        $charset = $this->charset;
        $max = strlen($charset) - 1;
        $code = '';
        for ($i = 0; $i < $this->length; $i++) {
            $code .= $charset[random_int(0, $max)];
        }

        return $code;
    }
}
