<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis\Exception;

use RuntimeException;

/**
 * Redis 层异常：连接失败、协议错误、`-ERR` 回复、超时。
 *
 * 不继承 `PDOException` 那类"按驱动分家"的做法——上层（cache / session / rate-limiter）
 * 只需要判断「Redis 不可用」这一件事，统一到本类即可。
 */
class RedisException extends RuntimeException
{
}
