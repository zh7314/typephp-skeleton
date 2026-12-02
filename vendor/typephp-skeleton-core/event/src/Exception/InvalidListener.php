<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Event\Exception;

use InvalidArgumentException;

/**
 * 监听器类没有实现 `EventListenerInterface`（或类不存在）。
 */
final class InvalidListener extends InvalidArgumentException
{
}
