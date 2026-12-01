<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/**
 * 结构化单行 JSON：给机器读（采集器/ELK）。字段固定，未知类型统一转字符串。
 */
final class JsonFormatter implements FormatterInterface
{
    /**
     * @param array<string, mixed> $context
     */
    public function format(Record $record, array $context = []): string
    {
        $payload = [
            'time' => $record->datetime,
            'channel' => $record->channel,
            'level' => $record->level,
            'severity' => $record->severity,
            'message' => $record->message,
        ];
        foreach ($context as $key => $value) {
            $payload[(string) $key] = $value;
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = '{"level":"error","message":"log json encode failed"}';
        }
        return $encoded . "\n";
    }
}
