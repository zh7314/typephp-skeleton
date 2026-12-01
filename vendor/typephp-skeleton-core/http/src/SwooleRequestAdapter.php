<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\UploadedFileInterface;

/**
 * Swoole 请求 → 框架 Request（唯一允许出现 Swoole 类型的边界之一，另一个是 server 包）。
 *
 * 映射范围：method / path / query / post / headers / cookies / files / rawBody / clientIp。
 * 头名统一小写；嵌套参数（`a[b][]`）压平成 `a[b][0]` 形式的字符串键，避免丢信息。
 */
final class SwooleRequestAdapter
{
    public static function adapt(\Swoole\Http\Request $raw): Request
    {
        $server = $raw->server;
        $uri = (string) ($server['request_uri'] ?? '/');
        $path = (string) ($server['path_info'] ?? '');
        if ($path === '') {
            $parsed = parse_url($uri, \PHP_URL_PATH);
            $path = is_string($parsed) && $parsed !== '' ? $parsed : '/';
        }

        return new Request(
            method: strtoupper((string) ($server['request_method'] ?? 'GET')),
            path: $path,
            query: self::flatten($raw->get ?? []),
            post: self::flatten($raw->post ?? []),
            headers: self::headers($raw->header ?? []),
            cookies: self::flatten($raw->cookie ?? []),
            rawBody: self::rawBody($raw),
            clientIp: (string) ($server['remote_addr'] ?? ''),
            files: self::files($raw->files ?? []),
        );
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, string>
     */
    public static function flatten(array $raw, string $prefix = ''): array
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
            $out[$name] = is_scalar($value) ? (string) $value : '';
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, string>
     */
    public static function headers(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            $out[strtolower((string) $key)] = is_array($value) ? implode(', ', array_map(strval(...), $value)) : (string) $value;
        }
        return $out;
    }

    /**
     * Swoole 的 files 结构：单文件是 name/type/tmp_name/error/size，多文件是嵌套数组。
     *
     * @param array<string, mixed> $raw
     * @return array<string, UploadedFileInterface>
     */
    public static function files(array $raw): array
    {
        $out = [];
        foreach ($raw as $field => $entry) {
            $name = (string) $field;
            if (!is_array($entry)) {
                continue;
            }
            if (isset($entry['tmp_name'])) {
                $out[$name] = UploadedFile::fromArray($entry, $name);
                continue;
            }
            foreach (self::files($entry) as $k => $file) {
                $out[$name . '[' . $k . ']'] = $file;
            }
        }
        return $out;
    }

    private static function rawBody(\Swoole\Http\Request $raw): string
    {
        $body = $raw->rawContent();
        return is_string($body) ? $body : '';
    }
}
