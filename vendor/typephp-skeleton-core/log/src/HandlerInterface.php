<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/** 日志处理器契约：先按阈值判断 `isHandling()`，再 `handle()` 落盘 */
interface HandlerInterface
{
    public function isHandling(Record $record): bool;

    /** @param array<string, mixed> $context */
    public function handle(Record $record, array $context = []): void;

    /** 刷缓冲 + 关闭句柄（优雅停机前必须调） */
    public function close(): void;
}
