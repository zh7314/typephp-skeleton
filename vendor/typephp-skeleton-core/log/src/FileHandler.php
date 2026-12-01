<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/**
 * 文件处理器：按日切割（`runtime/logs/app-2026-12-01.log`），句柄复用。
 *
 * 关键行为：
 * - **句柄不跨天复用**：写入前比对当前日期，变了就关旧句柄、开新文件；
 * - 写入包在 `CoroutineLock` 里，避免协程交错把半行写进去；
 * - 文件不可写时降级到 `error_log`，不因为写日志把请求打挂。
 */
final class FileHandler extends AbstractHandler
{
    private mixed $handle = null;

    private string $currentDate = '';

    private readonly CoroutineLock $lock;

    public function __construct(
        private readonly string $directory,
        private readonly string $prefix = 'app',
        private readonly string $extension = '.log',
        int $minSeverity = Level::DEBUG,
        ?FormatterInterface $formatter = null,
        int $flushBytes = 8192,
        ?CoroutineLock $lock = null,
    ) {
        parent::__construct($minSeverity, $formatter, $flushBytes);
        $this->lock = $lock ?? new CoroutineLock();
    }

    public function pathFor(string $date): string
    {
        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $this->prefix . '-' . $date . $this->extension;
    }

    public function currentPath(): string
    {
        return $this->pathFor($this->currentDate === '' ? date('Y-m-d') : $this->currentDate);
    }

    protected function beforeWrite(): void
    {
        $this->lock->lock();
    }

    protected function afterWrite(): void
    {
        $this->lock->unlock();
    }

    protected function write(string $payload): void
    {
        $date = date('Y-m-d');
        if ($this->handle === null || $this->currentDate !== $date) {
            $this->openFor($date);
        }
        if ($this->handle === null) {
            return;
        }
        $written = fwrite($this->handle, $payload);
        if ($written === false) {
            error_log('log write failed: ' . $this->currentPath());
        }
    }

    private function openFor(string $date): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
            $this->handle = null;
        }
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0777, true);
        }
        $path = $this->pathFor($date);
        $handle = @fopen($path, 'ab');
        if ($handle === false) {
            error_log('log open failed: ' . $path);
            return;
        }
        $this->handle = $handle;
        $this->currentDate = $date;
    }

    public function close(): void
    {
        parent::close();
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }
}
