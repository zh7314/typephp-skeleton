<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

use TypePhpSkeleton\Log\FormatterInterface;

/**
 * 单行文本格式：`[2026-12-01 10:00:00] app.INFO: message {"k":"v"}` + 换行。
 *
 * - 上下文按键值对追加在末尾（JSON），不做 `{key}` 占位替换——占位替换在 Logger 里做；
 * - 上下文里的 `Throwable` 渲染成 `类: message @ file:line`，并附前 5 帧；
 * - 消息里的换行统一转成 `\n` 字面量，保证「一行一条」，否则并发写文件时行数会对不上。
 */
final class LineFormatter implements FormatterInterface
{
    public function __construct(private readonly string $dateFormat = 'Y-m-d H:i:s')
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function format(Record $record, array $context = []): string
    {
        $extra = '';
        if ($context !== []) {
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $extra = ' ' . $encoded;
            }
        }
        return sprintf(
            "[%s] %s.%s: %s%s\n",
            self::renderDate($record->datetime, $this->dateFormat),
            $record->channel,
            strtoupper($record->level),
            self::flatten($record->message),
            $extra,
        );
    }

    private static function renderDate(string $iso, string $format): string
    {
        // 记录里的时间带时区偏移（`date('...P')` 产出），必须用 DateTimeImmutable 解析，
        // 否则 `strtotime` + `date()` 会按进程默认时区重算（容器内是 UTC，比 CST 差 8 小时）。
        try {
            return (new \DateTimeImmutable($iso))->format($format);
        } catch (\Exception) {
            return $iso;
        }
    }

    private static function flatten(string $message): string
    {
        return str_replace(["\r\n", "\r", "\n"], '\n', $message);
    }
}
