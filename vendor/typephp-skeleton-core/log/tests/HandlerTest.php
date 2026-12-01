<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Log\FileHandler;
use TypePhpSkeleton\Log\Level;
use TypePhpSkeleton\Log\Record;
use TypePhpSkeleton\Log\StreamHandler;

final class HandlerTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/typephp-log-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testFileHandlerWritesBufferedLinesOnFlush(): void
    {
        $handler = new FileHandler($this->dir, 'app', '.log', Level::DEBUG, null, 8192);
        $handler->handle(Record::make('app', 'info', 'first'));
        $handler->handle(Record::make('app', 'error', 'second'));

        // 未到 8KB，尚未落盘
        self::assertFileDoesNotExist($handler->pathFor(date('Y-m-d')));

        $handler->flush();
        $content = (string) file_get_contents($handler->pathFor(date('Y-m-d')));
        self::assertStringContainsString('app.INFO: first', $content);
        self::assertStringContainsString('app.ERROR: second', $content);
        self::assertSame(2, substr_count($content, "\n"));
    }

    public function testFileHandlerFlushesWhenBufferExceedsThreshold(): void
    {
        $handler = new FileHandler($this->dir, 'app', '.log', Level::DEBUG, null, 100);
        $handler->handle(Record::make('app', 'info', str_repeat('x', 200)));

        self::assertFileExists($handler->pathFor(date('Y-m-d')));
    }

    public function testFileHandlerRespectsMinimumSeverity(): void
    {
        $handler = new FileHandler($this->dir, 'app', '.log', Level::WARNING);
        self::assertFalse($handler->isHandling(Record::make('app', 'info', 'skip')));
        self::assertTrue($handler->isHandling(Record::make('app', 'warning', 'keep')));
    }

    public function testCloseFlushesAndMarksClosed(): void
    {
        $handler = new FileHandler($this->dir, 'app', '.log', Level::DEBUG, null, 8192);
        $handler->handle(Record::make('app', 'info', 'before-close'));
        $handler->close();

        self::assertTrue($handler->isClosed());
        self::assertStringContainsString('before-close', (string) file_get_contents($handler->pathFor(date('Y-m-d'))));
        self::assertFalse($handler->isHandling(Record::make('app', 'error', 'after-close')));
    }

    public function testDailyFileRotationUsesDateInName(): void
    {
        $handler = new FileHandler($this->dir, 'web', '.log');
        self::assertStringEndsWith('web-' . date('Y-m-d') . '.log', $handler->currentPath());
        self::assertStringEndsWith('web-2020-01-02.log', $handler->pathFor('2020-01-02'));
    }

    public function testStreamHandlerWritesToGivenResource(): void
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $handler = new StreamHandler($stream);
        $handler->handle(Record::make('app', 'info', 'to-stream'));
        $handler->flush();

        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        self::assertStringContainsString('to-stream', $content);
    }
}
