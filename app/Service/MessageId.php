<?php

declare(strict_types=1);

namespace App\Service;

use TypePhpSkeleton\Snowflake\Snowflake;

/**
 * 进程内共享的 snowflake 发号器（worker 内单例）。
 *
 * `Snowflake::fromConfig()` 会把 worker 位与 hostname/pid 哈希，天然适配
 * Swoole 多 worker 与多容器；这里只负责保持同一个实例以延续序列号。
 */
final class MessageId
{
    private static ?\TypePhpSkeleton\Snowflake\Snowflake $snowflake = null;

    public static function next(): int
    {
        if (self::$snowflake === null) {
            self::$snowflake = Snowflake::fromConfig();
        }

        return self::$snowflake->next();
    }
}
