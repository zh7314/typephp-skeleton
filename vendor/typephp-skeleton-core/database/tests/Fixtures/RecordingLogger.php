<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database\Tests\Fixtures;

use TypePhpSkeleton\Contracts\LoggerInterface;

/**
 * 内存里收日志的 logger：断言「记了几条、级别对不对、上下文里有什么」。
 */
final class RecordingLogger implements LoggerInterface
{
    /** @var array<int, array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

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

    public function log(string $level, string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }

    /** @return array<string, mixed> 最后一条的 context */
    public function lastContext(): array
    {
        $last = end($this->records);

        return is_array($last) ? $last['context'] : [];
    }
}
