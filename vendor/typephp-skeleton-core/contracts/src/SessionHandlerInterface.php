<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 会话存储契约（PSR-15 无关，对应 PHP \SessionHandlerInterface 的显式版本）。
 *
 * File 实现由 session 包提供；Redis 实现由 redis 包提供（都不在此包内）。
 */
interface SessionHandlerInterface
{
    public function read(string $id): string;

    public function write(string $id, string $data): bool;

    public function destroy(string $id): bool;

    public function gc(int $maxLifetime): int;
}
