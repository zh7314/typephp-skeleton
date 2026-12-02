<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis\Exception;

/**
 * 连接池取连接超时（池满且等不到归还）。
 *
 * 单独一个类是为了让上层能区分「Redis 挂了」（RedisException）和「池子打满」
 * ——前者重试大概率没救，后者往往是慢命令把连接占住了，观测口径完全不同。
 */
final class RedisPoolTimeoutException extends RedisException
{
}
