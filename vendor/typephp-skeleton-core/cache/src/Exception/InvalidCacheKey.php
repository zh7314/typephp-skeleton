<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cache\Exception;

/**
 * 非法缓存键：空串，或加前缀后超过 191 字节（兼容 MySQL 索引长度习惯，也避免日志被撑爆）。
 */
final class InvalidCacheKey extends CacheException
{
}
