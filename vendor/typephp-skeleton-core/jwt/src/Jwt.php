<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Jwt;

/**
 * 极简 JWT（仅 HS256）。
 *
 * 只实现 socket 一次性票据需要的最小能力：签发、校验、无校验读取 claims。
 * 不引入第三方 JWT 库（AOT 依赖准入以可编译为闸），也不支持 RS/ES 等非对称算法。
 */
final class Jwt
{
    public const ALG = 'HS256';

    /**
     * 签发 token。
     *
     * @param array<string, mixed> $claims
     */
    public static function encode(array $claims, string $secret): string
    {
        $header = ['typ' => 'JWT', 'alg' => self::ALG];
        $segments = [
            self::base64UrlEncode(self::jsonEncode($header)),
            self::base64UrlEncode(self::jsonEncode($claims)),
        ];
        $signingInput = $segments[0] . '.' . $segments[1];
        $segments[] = self::base64UrlEncode(self::sign($signingInput, $secret));

        return implode('.', $segments);
    }

    /**
     * 校验并返回 claims；失败抛 `JwtException`。
     *
     * @return array<string, mixed>
     */
    public static function verify(string $token, string $secret): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new JwtException('malformed token: expected 3 segments');
        }

        $header = self::decodeSegment($parts[0]);
        if (($header['alg'] ?? '') !== self::ALG) {
            throw new JwtException('unsupported alg: ' . self::stringOf($header['alg'] ?? null));
        }

        $expected = self::sign($parts[0] . '.' . $parts[1], $secret);
        $actual = self::base64UrlDecode($parts[2]);
        if (!hash_equals($expected, $actual)) {
            throw new JwtException('signature mismatch');
        }

        $claims = self::decodeSegment($parts[1]);
        $exp = $claims['exp'] ?? null;
        if (is_int($exp) && $exp < time()) {
            throw new JwtException('token expired');
        }

        return $claims;
    }

    /**
     * 校验失败返回 null 的便捷版本。
     *
     * @return array<string, mixed>|null
     */
    public static function tryVerify(string $token, string $secret): ?array
    {
        try {
            return self::verify($token, $secret);
        } catch (JwtException) {
            return null;
        }
    }

    /**
     * 不校验签名，只解出 payload（诊断/日志用，禁止用于鉴权决策）。
     *
     * @return array<string, mixed>
     */
    public static function claimsOf(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return [];
        }

        try {
            return self::decodeSegment($parts[1]);
        } catch (JwtException) {
            return [];
        }
    }

    /**
     * 从 `Authorization: Bearer xxx` 中取出 token；不是 Bearer 形态返回 null。
     */
    public static function bearer(string $authorization): ?string
    {
        $value = trim($authorization);
        if (strlen($value) <= 7) {
            return null;
        }
        if (strcasecmp(substr($value, 0, 7), 'bearer ') !== 0) {
            return null;
        }
        $token = trim(substr($value, 7));

        return $token === '' ? null : $token;
    }

    private static function sign(string $input, string $secret): string
    {
        return hash_hmac('sha256', $input, $secret, true);
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function jsonEncode(array $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new JwtException('json encode failed');
        }

        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeSegment(string $segment): array
    {
        $decoded = json_decode(self::base64UrlDecode($segment), true);
        if (!is_array($decoded)) {
            throw new JwtException('invalid json segment');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): string
    {
        $remainder = strlen($encoded) % 4;
        if ($remainder !== 0) {
            $encoded .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    private static function stringOf(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
