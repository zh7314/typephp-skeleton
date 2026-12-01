<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

use TypePhpSkeleton\Contracts\LoggerInterface;

/**
 * PSR-3 风格日志器（不依赖 psr/log 包，接口取自 contracts）。
 *
 * 一次 `info()` 的开销 = 拼一行字符串 + 追加到处理器缓冲；真正的 `fwrite` 由处理器按字节攒批。
 * 这是 A5 教训的直接产物：per-request `error_log`（每次一条 stderr 系统调用）把 random 压掉了 62%。
 */
final class Logger implements LoggerInterface
{
    /**
     * @param array<int, HandlerInterface> $handlers
     */
    public function __construct(
        private readonly string $channel = 'app',
        private readonly array $handlers = [],
    ) {
    }

    public function emergency(string $message, array $context = []): void
    {
        $this->log('emergency', $message, $context);
    }

    public function alert(string $message, array $context = []): void
    {
        $this->log('alert', $message, $context);
    }

    public function critical(string $message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function notice(string $message, array $context = []): void
    {
        $this->log('notice', $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        if ($this->handlers === []) {
            return;
        }
        $normalized = ContextNormalizer::normalize($context);
        $record = new Record(
            datetime: date('Y-m-d\TH:i:s.uP'),
            channel: $this->channel,
            level: strtolower($level),
            severity: Level::severity($level),
            message: self::interpolate($message, $normalized),
            context: $normalized,
        );
        foreach ($this->handlers as $handler) {
            if (!$handler->isHandling($record)) {
                continue;
            }
            $handler->handle($record, $normalized);
        }
    }

    public function channel(): string
    {
        return $this->channel;
    }

    /** 派生一个改了 channel 名的 logger（共用同一批处理器） */
    public function withName(string $channel): self
    {
        return new self($channel, $this->handlers);
    }

    /** 刷新所有处理器缓冲（优雅停机、进程退出前调） */
    public function flush(): void
    {
        foreach ($this->handlers as $handler) {
            $handler->flush();
        }
    }

    public function close(): void
    {
        foreach ($this->handlers as $handler) {
            $handler->close();
        }
    }

    /**
     * PSR-3 占位替换：`{name}` 用上下文里的标量替换；找不到或非标量则保持原样。
     *
     * @param array<string, mixed> $context
     */
    public static function interpolate(string $message, array $context): string
    {
        if ($context === [] || !str_contains($message, '{')) {
            return $message;
        }
        $replacements = [];
        foreach ($context as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $replacements['{' . $key . '}'] = (string) $value;
        }
        if ($replacements === []) {
            return $message;
        }
        return strtr($message, $replacements);
    }
}
