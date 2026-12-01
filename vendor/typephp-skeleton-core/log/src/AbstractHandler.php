<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/**
 * 处理器基类：阈值判断 + 格式化 + 字节缓冲。
 *
 * 为什么要缓冲：每次 `fwrite` 一次系统调用，压测下吞吐会掉一个量级（A5 的
 * `RequestLogMiddleware` 直接 `error_log` 就是活例子，random 从 88.5k 掉到 33.3k）。
 * 这里按字节攒批，够 `flushBytes` 或显式 `close()` 才落盘。
 */
abstract class AbstractHandler implements HandlerInterface
{
    protected string $buffer = '';

    protected readonly int $minSeverity;

    protected readonly FormatterInterface $formatter;

    protected readonly int $flushBytes;

    private bool $closed = false;

    public function __construct(int $minSeverity = Level::DEBUG, ?FormatterInterface $formatter = null, int $flushBytes = 8192)
    {
        $this->minSeverity = $minSeverity;
        $this->formatter = $formatter ?? new LineFormatter();
        $this->flushBytes = $flushBytes;
    }

    public function isHandling(Record $record): bool
    {
        return !$this->closed && $record->severity >= $this->minSeverity;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function handle(Record $record, array $context = []): void
    {
        $this->append($this->formatter->format($record, $context));
    }

    protected function append(string $line): void
    {
        $this->buffer .= $line;
        if ($this->flushBytes > 0 && strlen($this->buffer) >= $this->flushBytes) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->buffer === '') {
            return;
        }
        $payload = $this->buffer;
        $this->buffer = '';
        $this->beforeWrite();
        try {
            $this->write($payload);
        } finally {
            $this->afterWrite();
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->flush();
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** 协程锁的加锁/解锁钩子（文件类处理器覆写） */
    protected function beforeWrite(): void
    {
    }

    protected function afterWrite(): void
    {
    }

    /** 子类实现真正的落盘 */
    abstract protected function write(string $payload): void;
}
