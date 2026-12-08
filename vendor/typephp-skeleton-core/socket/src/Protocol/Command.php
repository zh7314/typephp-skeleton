<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Socket\Protocol;

/**
 * 通用命令名与错误码。
 *
 * 业务命令（如 `msg.send`）由 app 侧自行登记，这里只放网关/协议层必须认识的公共命令。
 */
final class Command
{
    public const AUTH_LOGIN = 'auth.login';
    public const HEARTBEAT = 'heartbeat';
    public const PING = 'ping';
    public const PONG = 'pong';
    public const ERROR = 'error';
    public const ACK = 'ack';

    /** 网关停机排水：主动告知客户端本节点即将关闭，请重连其它节点 */
    public const SERVER_DRAIN = 'server.drain';

    public const CODE_OK = 0;
    public const CODE_BAD_REQUEST = 40001;
    public const CODE_UNAUTHORIZED = 40101;
    public const CODE_NOT_FOUND = 40400;
    public const CODE_RATE_LIMIT = 42901;
    public const CODE_INTERNAL = 50010;

    public static function ack(string $reqId): Frame
    {
        return new Frame(self::ACK, $reqId);
    }

    public static function unauthorized(string $reqId, string $msg = 'unauthorized'): Frame
    {
        return Frame::error($reqId, self::CODE_UNAUTHORIZED, $msg);
    }

    public static function badRequest(string $reqId, string $msg): Frame
    {
        return Frame::error($reqId, self::CODE_BAD_REQUEST, $msg);
    }

    public static function notFound(string $reqId, string $msg = 'command not found'): Frame
    {
        return Frame::error($reqId, self::CODE_NOT_FOUND, $msg);
    }

    public static function rateLimited(string $reqId, string $msg = 'rate limit exceeded'): Frame
    {
        return Frame::error($reqId, self::CODE_RATE_LIMIT, $msg);
    }

    public static function internal(string $reqId, string $msg = 'internal error'): Frame
    {
        return Frame::error($reqId, self::CODE_INTERNAL, $msg);
    }
}
