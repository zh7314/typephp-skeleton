<?php

declare(strict_types=1);

namespace App\Controller;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Socket\Auth\Ticket;

/**
 * socket 鉴权票据发放（demo）。
 *
 * 真实项目应在这里接入自己的登录态/权限校验；骨架只按 `uid` 发一张短时票据，
 * 让客户端能完成「HTTP 登录 → WS 建连」这一跳。
 */
final class SocketController
{
    public function ticket(Request $request): Response
    {
        if (!(bool) Repository::get('socket.enabled', true)) {
            return Response::error('socket disabled', 404);
        }

        // 配置了发券令牌就 fail closed：缺头 401、错值 403，避免任意 uid 都能换到票据。
        $expected = (string) Repository::get('socket.ticket_issue_token', '');
        if ($expected !== '') {
            $actual = $request->header('x-ticket-token');
            if ($actual === '') {
                return Response::error('ticket token required', 401);
            }
            if (!hash_equals($expected, $actual)) {
                return Response::error('forbidden', 403);
            }
        }

        $uid = trim($request->input('uid'));
        if ($uid === '') {
            $body = $request->jsonBody();
            $uid = is_array($body) && is_string($body['uid'] ?? null) ? trim($body['uid']) : '';
        }
        if ($uid === '') {
            return Response::error('uid required', 400);
        }

        $ticket = Ticket::fromConfig()->issue($uid);

        return Response::json([
            'ticket' => $ticket,
            'ttl' => max(1, (int) Repository::get('socket.ticket_ttl', 60)),
        ]);
    }
}
