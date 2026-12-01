<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database;

/**
 * 连接池取用超时。
 *
 * 触发场景：并发高于池上限且单条连接持有时间过长，等待空闲连接超过 timeout。
 */
final class PoolTimeoutException extends \RuntimeException
{
}
