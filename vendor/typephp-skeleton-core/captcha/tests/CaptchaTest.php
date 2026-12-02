<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Captcha\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Captcha\Captcha;
use TypePhpSkeleton\Captcha\Exception\CaptchaException;
use TypePhpSkeleton\Captcha\SvgRenderer;
use TypePhpSkeleton\Captcha\Tests\Fixtures\FakeCache;

final class CaptchaTest extends TestCase
{
    private FakeCache $cache;

    private Captcha $captcha;

    protected function setUp(): void
    {
        $this->cache = new FakeCache();
        $cache = $this->cache;
        $this->captcha = new Captcha(
            $cache,
            4,
            120,
            3,
            'captcha:',
            'ABCD',
            new SvgRenderer(120, 40, static fn (int $min, int $max): int => $min),
            static fn (): int => $cache->now,
        );
    }

    public function testGenerateSvgChallenge(): void
    {
        $challenge = $this->captcha->generate('svg');

        self::assertSame(32, strlen($challenge->key));
        self::assertSame('svg', $challenge->type);
        self::assertSame(120, $challenge->expiresIn);
        self::assertNull($challenge->answer, 'answer must not leak by default');
        self::assertStringStartsWith('<svg', $challenge->svg);
        self::assertStringEndsWith('</svg>', $challenge->svg);
        self::assertStringNotContainsString('<text', $challenge->svg);
    }

    public function testGenerateWithAnswerForDebug(): void
    {
        $challenge = $this->captcha->generate('svg', true);

        self::assertNotNull($challenge->answer);
        self::assertSame(4, strlen($challenge->answer));
        self::assertMatchesRegularExpression('/^[ABCD]{4}$/', $challenge->answer);
    }

    public function testVerifyCorrectConsumesKey(): void
    {
        $challenge = $this->captcha->generate('svg', true);
        $verdict = $this->captcha->verify($challenge->key, (string) $challenge->answer);

        self::assertTrue($verdict->valid);
        self::assertSame('ok', $verdict->reason);
        self::assertSame(0, $verdict->remainingAttempts);
    }

    public function testReplayIsRejected(): void
    {
        $challenge = $this->captcha->generate('svg', true);
        $this->captcha->verify($challenge->key, (string) $challenge->answer);

        $replay = $this->captcha->verify($challenge->key, (string) $challenge->answer);

        self::assertFalse($replay->valid);
        self::assertSame('not_found_or_used', $replay->reason);
    }

    public function testWrongThenCorrectStillPasses(): void
    {
        $challenge = $this->captcha->generate('svg', true);

        $wrong = $this->captcha->verify($challenge->key, $this->wrongAnswer((string) $challenge->answer));
        self::assertFalse($wrong->valid);
        self::assertSame('mismatch', $wrong->reason);
        self::assertSame(2, $wrong->remainingAttempts);

        $right = $this->captcha->verify($challenge->key, (string) $challenge->answer);
        self::assertTrue($right->valid);
    }

    public function testAttemptsExhaustedDeletesKey(): void
    {
        $challenge = $this->captcha->generate('svg', true);
        $wrong = $this->wrongAnswer((string) $challenge->answer);

        $this->captcha->verify($challenge->key, $wrong);
        $this->captcha->verify($challenge->key, $wrong);
        $last = $this->captcha->verify($challenge->key, $wrong);

        self::assertFalse($last->valid);
        self::assertSame('attempts_exhausted', $last->reason);
        self::assertArrayNotHasKey('captcha:' . $challenge->key, $this->cache->items);

        // 次数用尽后，即使给正确答案也只能拿到「不存在/已用」
        $after = $this->captcha->verify($challenge->key, (string) $challenge->answer);
        self::assertSame('not_found_or_used', $after->reason);
    }

    public function testExpiredKeyIsRejected(): void
    {
        $challenge = $this->captcha->generate('svg', true);
        // 模拟 TTL 不精确的存储（如文件存储按秒取整）：读回来时记录还在，由服务层判过期
        $this->cache->purgeExpiredOnRead = false;
        $this->cache->advance(121);

        $verdict = $this->captcha->verify($challenge->key, (string) $challenge->answer);

        self::assertFalse($verdict->valid);
        self::assertSame('expired', $verdict->reason);
    }

    public function testUnknownKeyIsRejected(): void
    {
        $verdict = $this->captcha->verify('does-not-exist', 'ABCD');

        self::assertFalse($verdict->valid);
        self::assertSame('not_found_or_used', $verdict->reason);
    }

    public function testArithmeticChallenge(): void
    {
        $challenge = $this->captcha->generate('arithmetic', true);

        self::assertSame('arithmetic', $challenge->type);
        self::assertNotNull($challenge->answer);
        self::assertMatchesRegularExpression('/^\d{1,2}$/', $challenge->answer);
        self::assertStringStartsWith('<svg', $challenge->svg);
        self::assertStringNotContainsString('<text', $challenge->svg);
        self::assertTrue($this->captcha->verify($challenge->key, (string) $challenge->answer)->valid);
    }

    public function testInputIsTrimmedAndCaseInsensitive(): void
    {
        $challenge = $this->captcha->generate('svg', true);
        $input = ' ' . strtolower((string) $challenge->answer) . ' ';

        self::assertTrue($this->captcha->verify($challenge->key, $input)->valid);
    }

    public function testDiscardInvalidatesKey(): void
    {
        $challenge = $this->captcha->generate('svg', true);
        $this->captcha->discard($challenge->key);

        self::assertSame('not_found_or_used', $this->captcha->verify($challenge->key, (string) $challenge->answer)->reason);
    }

    public function testUnknownTypeThrows(): void
    {
        $this->expectException(CaptchaException::class);

        $this->captcha->generate('audio');
    }

    public function testTtlAndPrefixReachTheCache(): void
    {
        $challenge = $this->captcha->generate('svg');

        self::assertCount(1, $this->cache->setCalls);
        self::assertSame('captcha:' . $challenge->key, $this->cache->setCalls[0]['key']);
        self::assertSame(120, $this->cache->setCalls[0]['ttl']);
    }

    private function wrongAnswer(string $answer): string
    {
        return $answer === 'AAAA' ? 'BBBB' : 'AAAA';
    }
}
