<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/**
 * 一条日志记录（值对象）。时间戳在**构造时**定格，格式化器只负责渲染。
 */
final class Record
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $datetime,
        public readonly string $channel,
        public readonly string $level,
        public readonly int $severity,
        public readonly string $message,
        public readonly array $context = [],
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function make(
        string $channel,
        string $level,
        string $message,
        array $context = [],
        string $datetime = '',
    ): self {
        $name = strtolower($level);
        if (!Level::isValid($name)) {
            $name = 'info';
        }
        return new self(
            datetime: $datetime === '' ? gmdate('Y-m-d\TH:i:s') . '.000000+00:00' : $datetime,
            channel: $channel,
            level: $name,
            severity: Level::severity($name),
            message: $message,
            context: $context,
        );
    }
}
