<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Config\Repository;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Session\Exception\SessionException;
use TypePhpSkeleton\Session\Session;
use TypePhpSkeleton\Session\SessionManager;

/**
 * SessionManager 单测：cookie 解析/下发、非法 ID 替换、regenerate 换 ID、登出过期。
 *
 * 全部走 file handler 指向临时目录，不依赖 Redis。
 */
final class SessionManagerTest extends TestCase
{
    private const COOKIE = 'test_sid';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'typephp-sessmgr-' . bin2hex(random_bytes(6));
        $this->applyEnv();
    }

    protected function tearDown(): void
    {
        foreach (['STORE', 'COOKIE_NAME', 'LIFETIME', 'SAME_SITE', 'SECURE', 'HTTP_ONLY', 'FILE_PATH'] as $key) {
            putenv('TYPEPHP_SKELETON_SESSION_' . $key);
        }
        Repository::reset();
        SessionManager::reset();

        if (is_dir($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->directory);
        }
    }

    private function applyEnv(bool $secure = false): void
    {
        putenv('TYPEPHP_SKELETON_SESSION_STORE=file');
        putenv('TYPEPHP_SKELETON_SESSION_COOKIE_NAME=' . self::COOKIE);
        putenv('TYPEPHP_SKELETON_SESSION_LIFETIME=3600');
        putenv('TYPEPHP_SKELETON_SESSION_SAME_SITE=Lax');
        putenv('TYPEPHP_SKELETON_SESSION_SECURE=' . ($secure ? '1' : '0'));
        putenv('TYPEPHP_SKELETON_SESSION_HTTP_ONLY=1');
        putenv('TYPEPHP_SKELETON_SESSION_FILE_PATH=' . $this->directory);

        Repository::reset();
        SessionManager::reset();
    }

    private function request(array $cookies = []): Request
    {
        return new Request('GET', '/', cookies: $cookies);
    }

    public function testNewSessionGetsCookieHeader(): void
    {
        $session = SessionManager::start($this->request());
        self::assertTrue($session->isFresh());
        self::assertTrue(Session::isValidId($session->id()));

        $session->set('visits', 1);
        $response = SessionManager::commit($session, Response::json(['ok' => true]));

        $cookie = $response->headers['Set-Cookie'] ?? '';
        self::assertStringContainsString(self::COOKIE . '=' . $session->id(), $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
        self::assertStringContainsString('Max-Age=3600', $cookie);
        self::assertStringNotContainsString('Secure', $cookie);
    }

    public function testExistingCookieIsReusedWithoutNewCookieHeader(): void
    {
        $first = SessionManager::start($this->request());
        $first->set('visits', 1);
        SessionManager::commit($first, Response::json([]));

        $second = SessionManager::start($this->request([self::COOKIE => $first->id()]));
        self::assertFalse($second->isFresh());
        self::assertSame($first->id(), $second->id());
        self::assertSame(1, $second->get('visits'));

        $second->set('visits', 2);
        $response = SessionManager::commit($second, Response::json([]));
        self::assertArrayNotHasKey('Set-Cookie', $response->headers);
    }

    public function testInvalidCookieValueIsReplaced(): void
    {
        $session = SessionManager::start($this->request([self::COOKIE => '../../etc/passwd']));

        self::assertTrue($session->isFresh());
        self::assertNotSame('../../etc/passwd', $session->id());
        self::assertTrue(Session::isValidId($session->id()));
    }

    public function testRegenerateIssuesNewCookie(): void
    {
        $session = SessionManager::start($this->request());
        $session->set('user_id', 7);
        SessionManager::commit($session, Response::json([]));

        $oldId = $session->id();
        $newId = $session->regenerate();
        $response = SessionManager::commit($session, Response::json([]));

        self::assertNotSame($oldId, $newId);
        $cookie = $response->headers['Set-Cookie'] ?? '';
        self::assertStringContainsString(self::COOKIE . '=' . $newId, $cookie);
        self::assertStringNotContainsString($oldId, $cookie);
    }

    public function testDestroyExpiresCookie(): void
    {
        $session = SessionManager::start($this->request());
        $session->set('k', 'v');
        SessionManager::commit($session, Response::json([]));

        $response = SessionManager::destroy($session, Response::json([]));
        $cookie = $response->headers['Set-Cookie'] ?? '';

        self::assertStringContainsString(self::COOKIE . '=;', $cookie);
        self::assertStringContainsString('Max-Age=0', $cookie);
    }

    public function testSecureFlagIsEmittedWhenConfigured(): void
    {
        $this->applyEnv(true);

        $session = SessionManager::start($this->request());
        $header = SessionManager::cookieHeader($session);

        self::assertStringContainsString('; Secure', $header);
    }

    public function testUnknownHandlerIsRejected(): void
    {
        $this->expectException(SessionException::class);
        SessionManager::handler('memcached');
    }
}
