<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Session\FileSessionHandler;
use TypePhpSkeleton\Session\Session;

/**
 * FileSessionHandler 单测：真落盘到临时目录，覆盖路径穿越、GC、跨处理器恢复。
 */
final class FileSessionHandlerTest extends TestCase
{
    private string $directory;

    private FileSessionHandler $handler;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'typephp-sess-' . bin2hex(random_bytes(6));
        $this->handler = new FileSessionHandler($this->directory);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->directory);
        }
    }

    public function testWriteReadDestroy(): void
    {
        $id = Session::newId();

        self::assertSame('', $this->handler->read($id));
        self::assertTrue($this->handler->write($id, '{"a":1}'));
        self::assertSame('{"a":1}', $this->handler->read($id));
        self::assertTrue($this->handler->destroy($id));
        self::assertFalse($this->handler->destroy($id));
        self::assertSame('', $this->handler->read($id));
    }

    public function testRejectsPathTraversalIds(): void
    {
        self::assertFalse($this->handler->write('../../etc/passwd', 'x'));
        self::assertSame('', $this->handler->read('../../etc/passwd'));
        self::assertFalse($this->handler->destroy('../../etc/passwd'));
        // 目录里不应出现任何东西
        self::assertSame([], glob($this->directory . '/*') ?: []);
    }

    public function testCreatesDirectoryOnFirstWrite(): void
    {
        $nested = $this->directory . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b';
        $handler = new FileSessionHandler($nested);

        self::assertTrue($handler->write(Session::newId(), '{}'));
        self::assertDirectoryExists($nested);
    }

    public function testGcRemovesExpiredFiles(): void
    {
        $old = Session::newId();
        $fresh = Session::newId();
        $this->handler->write($old, '{}');
        $this->handler->write($fresh, '{}');

        // 把一个文件的 mtime 改成 1 小时前
        $oldPath = $this->directory . DIRECTORY_SEPARATOR . 'sess_' . $old;
        touch($oldPath, time() - 3600);

        self::assertSame(1, $this->handler->gc(60));
        self::assertFileDoesNotExist($oldPath);
        self::assertSame('{}', $this->handler->read($fresh));
        self::assertSame(0, $this->handler->gc(0));
    }

    public function testSessionPersistsAcrossHandlerInstances(): void
    {
        $session = new Session($this->handler, Session::newId(), 7200, true);
        $session->set('user_id', 7);
        $session->save();

        $reloaded = new Session(new FileSessionHandler($this->directory), $session->id(), 7200);

        self::assertSame(7, $reloaded->get('user_id'));
    }
}
