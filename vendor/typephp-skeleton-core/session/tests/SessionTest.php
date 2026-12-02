<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Session\Session;
use TypePhpSkeleton\Session\Tests\Fixtures\ArraySessionHandler;

/**
 * Session 单测：读写语义、按需写盘、跨实例恢复、regenerate 的旧 ID 失效。
 */
final class SessionTest extends TestCase
{
    private ArraySessionHandler $handler;

    protected function setUp(): void
    {
        $this->handler = new ArraySessionHandler();
    }

    private function newSession(bool $fresh = false): Session
    {
        $id = Session::newId();
        $session = new Session($this->handler, $id, 7200, $fresh);
        $session->start();

        return $session;
    }

    public function testGetSetAndHas(): void
    {
        $session = $this->newSession();

        self::assertSame('fallback', $session->get('nope', 'fallback'));
        self::assertFalse($session->has('nope'));

        $session->set('user', ['id' => 7, 'name' => '中文']);
        self::assertTrue($session->has('user'));
        self::assertSame(['id' => 7, 'name' => '中文'], $session->get('user'));
    }

    public function testPutPullForgetFlush(): void
    {
        $session = $this->newSession();
        $session->put(['a' => 1, 'b' => 2]);
        self::assertSame(['a' => 1, 'b' => 2], $session->all());

        self::assertSame(1, $session->pull('a'));
        self::assertFalse($session->has('a'));

        $session->forget('b');
        self::assertSame([], $session->all());

        $session->set('c', 3);
        $session->flush();
        self::assertSame([], $session->all());
    }

    public function testSaveOnlyWritesWhenDirtyOrFresh(): void
    {
        $session = $this->newSession(true);
        // 新建但没改：fresh 也要落一次，保证客户端拿到 ID 后服务端有记录
        self::assertTrue($session->save());
        self::assertSame(1, $this->handler->writes);

        // 再存一次：不脏不新 → 不写
        self::assertTrue($session->save());
        self::assertSame(1, $this->handler->writes);

        $session->set('k', 'v');
        self::assertTrue($session->save());
        self::assertSame(2, $this->handler->writes);
    }

    public function testSecondInstanceReadsPersistedData(): void
    {
        $session = $this->newSession(true);
        $session->set('user_id', 42);
        $session->save();

        $reloaded = new Session($this->handler, $session->id(), 7200);
        self::assertSame(42, $reloaded->get('user_id'));
    }

    public function testRegenerateDestroysOldIdAndKeepsData(): void
    {
        $session = $this->newSession(true);
        $session->set('user_id', 42);
        $session->save();

        $oldId = $session->id();
        $newId = $session->regenerate();

        self::assertNotSame($oldId, $newId);
        self::assertTrue($session->isFresh());
        self::assertSame(42, $session->get('user_id'));
        self::assertSame(1, $this->handler->destroys);
        self::assertFalse(array_key_exists($oldId, $this->handler->data));

        $session->save();
        self::assertTrue(array_key_exists($newId, $this->handler->data));
    }

    public function testDestroyClearsStorageAndData(): void
    {
        $session = $this->newSession(true);
        $session->set('k', 'v');
        $session->save();

        self::assertTrue($session->destroy());
        self::assertSame([], $session->all());
        self::assertFalse(array_key_exists($session->id(), $this->handler->data));
    }

    public function testCorruptedPayloadFallsBackToEmptySession(): void
    {
        $id = Session::newId();
        $this->handler->data[$id] = 'not-json';

        $session = new Session($this->handler, $id, 7200);
        $session->start();

        self::assertSame([], $session->all());
        self::assertNull($session->get('anything'));
    }

    public function testIdShape(): void
    {
        $id = Session::newId();
        self::assertTrue(Session::isValidId($id));
        self::assertSame(32, strlen($id));

        self::assertFalse(Session::isValidId(''));
        self::assertFalse(Session::isValidId('../../etc/passwd'));
        self::assertFalse(Session::isValidId(str_repeat('g', 32)));
        self::assertFalse(Session::isValidId(str_repeat('a', 31)));
    }
}
