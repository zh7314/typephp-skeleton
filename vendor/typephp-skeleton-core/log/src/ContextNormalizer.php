<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/**
 * 上下文归一化：把任意值转成「可 JSON 化」的标量/数组。
 *
 * - `Throwable` → `类: message @ file:line`（`exception` 键），并把前 5 帧放进 `trace`；
 * - 标量原样，`null` → 'null'，数组递归，其它对象 → 类名。
 */
final class ContextNormalizer
{
    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function normalize(array $context): array
    {
        $result = [];
        foreach ($context as $key => $value) {
            $result[(string) $key] = self::value($value);
        }
        return $result;
    }

    public static function value(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }
        if ($value instanceof \Throwable) {
            return self::describe($value);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::value($item);
            }
            return $result;
        }
        if (is_object($value)) {
            return 'object(' . $value::class . ')';
        }
        return (string) $value;
    }

    public static function describe(\Throwable $exception): string
    {
        $frames = [];
        $trace = $exception->getTrace();
        $limit = count($trace) < 5 ? count($trace) : 5;
        for ($i = 0; $i < $limit; $i++) {
            $frame = $trace[$i];
            $frames[] = (string) ($frame['class'] ?? '') . (string) ($frame['type'] ?? '')
                . (string) ($frame['function'] ?? '') . '@' . (string) ($frame['line'] ?? '?');
        }
        $suffix = $frames === [] ? '' : ' [trace: ' . implode(' <- ', $frames) . ']';
        return get_class($exception) . ': ' . $exception->getMessage()
            . ' @ ' . $exception->getFile() . ':' . $exception->getLine() . $suffix;
    }
}
