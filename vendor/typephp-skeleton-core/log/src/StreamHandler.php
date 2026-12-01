<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/**
 * 标准输出/标准错误处理器（容器环境交给 stdout 采集）。
 *
 * `$stream` 支持 `'stdout'`、`'stderr'`，或直接传一个已打开的 stream resource（单测用 `php://memory`）。
 * stdout 不缓冲：容器日志本来就是行缓冲，攒批反而延迟观测；需要缓冲的用 FileHandler。
 */
final class StreamHandler extends AbstractHandler
{
    private mixed $stream;

    private bool $ownsStream;

    public function __construct(
        mixed $stream = 'stdout',
        int $minSeverity = Level::DEBUG,
        ?FormatterInterface $formatter = null,
    ) {
        parent::__construct($minSeverity, $formatter, 0);
        if (is_resource($stream)) {
            $this->stream = $stream;
            $this->ownsStream = false;
            return;
        }
        $name = (string) $stream;
        $path = $name === 'stderr' ? 'php://stderr' : 'php://stdout';
        $handle = @fopen($path, 'wb');
        $this->stream = $handle === false ? null : $handle;
        $this->ownsStream = true;
    }

    protected function write(string $payload): void
    {
        if (!is_resource($this->stream)) {
            return;
        }
        fwrite($this->stream, $payload);
    }

    public function close(): void
    {
        parent::close();
        if ($this->ownsStream && is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }
}
