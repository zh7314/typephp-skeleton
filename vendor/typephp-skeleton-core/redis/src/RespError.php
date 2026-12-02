<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis;

/**
 * Redis 的错误回复（`-ERR ...`）。
 *
 * 为什么单独一个类而不是直接抛：数组回复里可能嵌错误项（例如 `EXEC` 的结果），
 * 解析阶段得先把它表示出来，由调用方决定是抛还是当作数据。
 */
final class RespError
{
    public function __construct(public readonly string $message)
    {
    }
}
