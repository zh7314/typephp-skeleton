<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Socket\Auth;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Jwt\Jwt;
use TypePhpSkeleton\Redis\Redis;
use TypePhpSkeleton\Socket\Protocol\SocketKeys;

/**
 * 一次性连接票据（socket 鉴权）。
 *
 * 为什么不用裸 JWT 直接连：JWT 在有效期内可无限次重放。这里把 `jti` 同时写进 Redis，
 * 消费时用 `DEL` 的返回值做「谁先删到谁赢」的原子判定——同一张票只能换到一条连接。
 * 票据 TTL 很短（默认 60s），只承担「HTTP 登录 → WS 建连」这一跳。
 */
final class Ticket
{
    public function __construct(private readonly string $secret, private readonly int $ttl)
    {
    }

    public static function fromConfig(): Ticket
    {
        return new Ticket(
            (string) Repository::get('socket.ticket_secret', ''),
            max(1, (int) Repository::get('socket.ticket_ttl', 60)),
        );
    }

    /**
     * 签发票据。非敏感声明可随票携带（设备、版本等），保留键会被覆盖。
     *
     * @param array<string, mixed> $claims
     */
    public function issue(string $uid, array $claims = []): string
    {
        $jti = bin2hex(random_bytes(16));
        $now = time();

        $payload = $claims;
        $payload['sub'] = $uid;
        $payload['jti'] = $jti;
        $payload['iat'] = $now;
        $payload['exp'] = $now + $this->ttl;

        Redis::set(SocketKeys::ticket($jti), $uid, $this->ttl);

        return Jwt::encode($payload, $this->secret);
    }

    /**
     * 消费票据：签名通过且 `jti` 未被用过才返回会话信息。
     *
     * @return array{uid: string, jti: string, claims: array<string, mixed>}|null
     */
    public function consume(string $token): ?array
    {
        $claims = Jwt::tryVerify($token, $this->secret);
        if ($claims === null) {
            return null;
        }

        $jti = $claims['jti'] ?? null;
        $uid = $claims['sub'] ?? null;
        if (!is_string($jti) || $jti === '' || !is_string($uid) || $uid === '') {
            return null;
        }

        // DEL 是原子消费：并发建连时只有一条能拿到 1，其余拿到 0。
        if (Redis::del([SocketKeys::ticket($jti)]) !== 1) {
            return null;
        }

        return ['uid' => $uid, 'jti' => $jti, 'claims' => $claims];
    }
}
