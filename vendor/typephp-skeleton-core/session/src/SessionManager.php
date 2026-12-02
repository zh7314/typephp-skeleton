<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session;

use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Contracts\SessionHandlerInterface;
use TypePhpSkeleton\Session\Exception\SessionException;

/**
 * 会话门面（C3）：`start()` 从请求拿 ID 建会话，`commit()` 落盘并（必要时）回写 cookie。
 *
 * 为什么要门面而不是中间件：C 阶段只做组件，中间件属于 F 阶段（AdminCheckMiddleware 那一层）。
 * 组件层保持「给你 Request/Response，你来决定何时开、何时存」，方便单测与局部使用。
 *
 * cookie 只在新会话 / regenerate 之后下发（`Set-Cookie`），不是每个响应都带——
 * 否则每个静态资源请求都多一个头，且 `Max-Age` 每次刷新等于把 TTL 变成滑动过期，与 Redis TTL 语义不一致。
 */
final class SessionManager
{
    /** @var array<string, SessionHandlerInterface> */
    private static array $handlers = [];

    private const ALLOWED_SAME_SITE = ['Lax', 'Strict', 'None'];

    public static function start(Request $request): Session
    {
        $name = (string) Repository::get('session.cookie_name', 'typephp_session');
        $cookieId = $request->cookie($name);

        $fresh = !Session::isValidId($cookieId);
        $id = $fresh ? Session::newId() : $cookieId;

        $session = new Session(
            self::handler(),
            $id,
            (int) Repository::get('session.lifetime', 7200),
            $fresh,
        );
        $session->start();

        return $session;
    }

    /**
     * 落盘 + 回写 cookie。新建会话（含刚 regenerate）必须下发，否则客户端下次拿不到 ID。
     */
    public static function commit(Session $session, Response $response): Response
    {
        // 先取「是否需要下发」，save() 会把 fresh 清掉
        $needCookie = $session->isFresh();
        $session->save();

        if (!$needCookie) {
            return $response;
        }

        return $response->withHeader('Set-Cookie', self::cookieHeader($session));
    }

    /** 主动销毁（登出）：删存储 + 让 cookie 立刻过期 */
    public static function destroy(Session $session, Response $response): Response
    {
        $session->destroy();

        return $response->withHeader('Set-Cookie', self::cookieHeader($session, true));
    }

    public static function handler(?string $name = null): SessionHandlerInterface
    {
        $resolved = $name ?? (string) Repository::get('session.store', 'file');
        if (array_key_exists($resolved, self::$handlers)) {
            return self::$handlers[$resolved];
        }

        $handler = self::make($resolved);
        self::$handlers[$resolved] = $handler;

        return $handler;
    }

    public static function cookieHeader(Session $session, bool $expired = false): string
    {
        $name = (string) Repository::get('session.cookie_name', 'typephp_session');
        $lifetime = $expired ? 0 : $session->lifetime();

        $parts = [$name . '=' . ($expired ? '' : $session->id())];
        $parts[] = 'Path=' . self::cookiePath();

        $domain = (string) Repository::get('session.domain', '');
        if ($domain !== '') {
            $parts[] = 'Domain=' . $domain;
        }

        $parts[] = 'Max-Age=' . $lifetime;
        $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', time() + $lifetime);

        if ((bool) Repository::get('session.secure', false)) {
            $parts[] = 'Secure';
        }
        if ((bool) Repository::get('session.http_only', true)) {
            $parts[] = 'HttpOnly';
        }

        $sameSite = (string) Repository::get('session.same_site', 'Lax');
        if (in_array($sameSite, self::ALLOWED_SAME_SITE, true)) {
            $parts[] = 'SameSite=' . $sameSite;
        }

        return implode('; ', $parts);
    }

    public static function reset(): void
    {
        self::$handlers = [];
    }

    private static function cookiePath(): string
    {
        $path = (string) Repository::get('session.path', '/');

        return $path === '' ? '/' : $path;
    }

    private static function make(string $name): SessionHandlerInterface
    {
        $lifetime = (int) Repository::get('session.lifetime', 7200);

        switch ($name) {
            case 'file':
                return new FileSessionHandler((string) Repository::get('session.file_path', 'runtime/sessions'));
            case 'redis':
                return new RedisSessionHandler(
                    (string) Repository::get('session.redis_prefix', 'session:'),
                    $lifetime,
                );
            default:
                throw new SessionException('unknown session handler: ' . $name);
        }
    }
}
