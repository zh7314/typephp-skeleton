<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Query;

use InvalidArgumentException;

/**
 * 标识符（表名 / 列名）白名单转义。
 *
 * 值一律走参数绑定，但**列名、表名、排序方向没法绑定**，只能拼进 SQL。
 * 所以这里做两件事：
 *  1. 正则白名单（`^[A-Za-z_][A-Za-z0-9_]{0,63}$`），只认「字母或下划线开头、字母数字下划线」；
 *  2. 通过后再加反引号。
 *
 * 白名单而不是「转义危险字符」：转义总有漏网之鱼（反引号、注释、反斜杠），
 * 白名单只放过确定安全的形态，误杀比放行便宜得多。
 */
final class Identifier
{
    /** MySQL 标识符上限 64 字符 */
    private const PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    /**
     * 支持 `col`、`table.col`、`table.*`、`*`。
     */
    public static function wrap(string $identifier): string
    {
        if ($identifier === '*') {
            return '*';
        }

        $parts = explode('.', $identifier);
        if (count($parts) > 2) {
            throw self::invalid($identifier);
        }

        $last = count($parts) - 1;
        $wrapped = [];
        foreach ($parts as $index => $part) {
            // 只有 `table.*` 这种「最后一段是星号」放行，单独的 `.` 或 `*.x` 都不合法
            if ($part === '*' && $index === $last && $index > 0) {
                $wrapped[] = '*';
                continue;
            }
            if (preg_match(self::PATTERN, $part) !== 1) {
                throw self::invalid($identifier);
            }
            $wrapped[] = '`' . $part . '`';
        }

        return implode('.', $wrapped);
    }

    /**
     * select 列专用：允许 `col as alias`（大小写不敏感，两侧都过白名单）。
     */
    public static function wrapWithAlias(string $column): string
    {
        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', trim($column), $matches) === 1) {
            return self::wrap(trim($matches[1])) . ' AS ' . self::wrap(trim($matches[2]));
        }

        return self::wrap($column);
    }

    private static function invalid(string $identifier): InvalidArgumentException
    {
        return new InvalidArgumentException(
            '非法标识符（只允许字母/数字/下划线，可带一段表名前缀）：' . $identifier
        );
    }
}
