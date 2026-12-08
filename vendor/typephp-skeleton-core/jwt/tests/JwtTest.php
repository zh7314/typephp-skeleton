<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Jwt\Jwt;
use TypePhpSkeleton\Jwt\JwtException;

final class JwtTest extends TestCase
{
    private const SECRET = 'test-secret';

    public function testEncodeVerifyRoundTrip(): void
    {
        $token = Jwt::encode(['sub' => 'u1', 'exp' => time() + 60], self::SECRET);
        $claims = Jwt::verify($token, self::SECRET);

        self::assertSame('u1', $claims['sub']);
        self::assertSame(3, count(explode('.', $token)));
    }

    public function testVerifyRejectsWrongSecret(): void
    {
        $token = Jwt::encode(['sub' => 'u1', 'exp' => time() + 60], self::SECRET);

        $this->expectException(JwtException::class);
        Jwt::verify($token, 'other-secret');
    }

    public function testVerifyRejectsTamperedPayload(): void
    {
        $token = Jwt::encode(['sub' => 'u1', 'exp' => time() + 60], self::SECRET);
        $parts = explode('.', $token);
        $parts[1] = rtrim(strtr(base64_encode('{"sub":"hacker"}'), '+/', '-_'), '=');

        $this->expectException(JwtException::class);
        Jwt::verify(implode('.', $parts), self::SECRET);
    }

    public function testVerifyRejectsExpired(): void
    {
        $token = Jwt::encode(['sub' => 'u1', 'exp' => time() - 1], self::SECRET);

        $this->expectException(JwtException::class);
        Jwt::verify($token, self::SECRET);
    }

    public function testTryVerifyReturnsNullOnFailure(): void
    {
        self::assertNull(Jwt::tryVerify('not-a-token', self::SECRET));
        self::assertNotNull(Jwt::tryVerify(Jwt::encode(['sub' => 'u'], self::SECRET), self::SECRET));
    }

    public function testClaimsOfReadsPayloadWithoutVerifying(): void
    {
        $token = Jwt::encode(['sub' => 'u9'], self::SECRET);

        self::assertSame('u9', Jwt::claimsOf($token)['sub']);
        self::assertSame([], Jwt::claimsOf('broken'));
    }

    public function testBearer(): void
    {
        self::assertSame('abc', Jwt::bearer('Bearer abc'));
        self::assertSame('abc', Jwt::bearer('bearer abc'));
        self::assertNull(Jwt::bearer('Basic abc'));
        self::assertNull(Jwt::bearer('Bearer'));
    }
}
