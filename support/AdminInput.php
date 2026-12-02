<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Contracts\Request;

/**
 * 后台兼容层的入参读取（Z2 起所有 admin 端点共用）。
 *
 * 为什么需要它：Swoole 只把 `application/x-www-form-urlencoded` / `multipart`
 * 解析进 `$request->post`，`application/json` 只会落在 `rawBody`。
 * 而 admin_ui 用的 axios 默认发 JSON —— 只读 `post` 会导致「前端明明传了参数，
 * 后端一律当空」，登录/分页全挂。这里统一按
 * 表单优先 → JSON 兜底 的顺序取值，并把嵌套结构压平成 `where[status]` 这类字符串键，
 * 与 webman 版 `$request->param()` 的行为对齐。
 *
 * 空串 / null 一律不写入结果：Z 层约定「过滤条件非空才生效」（docs §12.1）。
 */
final class AdminInput
{
    /** query + post，post 为空时解析 JSON 体并压平 */
    public static function params(Request $request): array
    {
        if ($request->post !== []) {
            return array_merge($request->query, $request->post);
        }

        return array_merge($request->query, self::jsonBody($request));
    }

    public static function get(Request $request, string $name, string $default = ''): string
    {
        $value = self::params($request)[$name] ?? '';

        return $value === '' ? $default : $value;
    }

    public static function int(Request $request, string $name, int $default = 0): int
    {
        $value = self::get($request, $name);
        if ($value === '') {
            return $default;
        }

        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * 取某个前缀下的全部键，如 `where` → `{status: '10'}`。
     *
     * @return array<string, string>
     */
    public static function group(Request $request, string $prefix): array
    {
        $out = [];
        $head = $prefix . '[';
        foreach (self::params($request) as $key => $value) {
            if (!str_starts_with($key, $head)) {
                continue;
            }
            $name = substr($key, strlen($head), -1);
            // 空值不参与过滤（docs §12.1：非空才生效）
            if ($name === '' || $value === '') {
                continue;
            }
            $out[$name] = $value;
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function jsonBody(Request $request): array
    {
        $body = trim($request->rawBody);
        if ($body === '' || ($body[0] !== '{' && $body[0] !== '[')) {
            return [];
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [];
        }

        return self::flatten($decoded);
    }

    /**
     * @param array<mixed> $raw
     * @return array<string, string>
     */
    private static function flatten(array $raw, string $prefix = ''): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . (string) $key . ']';
            if (is_array($value)) {
                foreach (self::flatten($value, $name) as $k => $v) {
                    $out[$k] = $v;
                }
                continue;
            }
            if ($value === null) {
                continue;
            }
            if (is_bool($value)) {
                $out[$name] = $value ? '1' : '0';
                continue;
            }
            $out[$name] = is_scalar($value) ? (string) $value : '';
        }

        return $out;
    }
}
