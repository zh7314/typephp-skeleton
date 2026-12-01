<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 日志契约：方法签名与 PSR-3 一致，但不依赖 psr/log 包（SP6 结论）。
 */
interface LoggerInterface
{
    /** @param array<string, mixed> $context */
    public function emergency(string $message, array $context = []): void;

    /** @param array<string, mixed> $context */
    public function alert(string $message, array $context = []): void;

    /** @param array<string, mixed> $context */
    public function critical(string $message, array $context = []): void;

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void;

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void;

    /** @param array<string, mixed> $context */
    public function notice(string $message, array $context = []): void;

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void;

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void;

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void;
}
