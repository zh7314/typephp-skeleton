<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http;

use TypePhpSkeleton\Contracts\Response;

/**
 * 框架 Response → Swoole 响应（唯一允许出现 Swoole 类型的边界之一）。
 *
 * 负责：状态码、响应头、Content-Length、gzip 协商压缩、Cookie 下发。
 * 压缩策略：状态 200–299、响应体 ≥ 1KB、客户端接受 gzip、类型在白名单内、且未自带 Content-Encoding。
 */
final class SwooleResponseWriter
{
    public const COMPRESS_MIN_BYTES = 1024;
    public const COMPRESS_LEVEL = 5;

    public static function write(\Swoole\Http\Response $res, Response $response, string $acceptEncoding = ''): void
    {
        $headers = $response->headers;
        $body = $response->body;

        if (self::shouldCompress($response->status, $body, $headers, $acceptEncoding)) {
            $compressed = gzencode($body, self::COMPRESS_LEVEL);
            if ($compressed !== false) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
                $headers['Vary'] = 'Accept-Encoding';
            }
        }

        // ⚠️ 不要自己写 Content-Length：Swoole 的 `end($body)` 会按实际长度自动补，
        //    而我们一旦在带 Accept-Encoding 的请求上手动设置它，Swoole 每个请求都会打
        //    WARNING 7105 "The client has set 'Accept-Encoding', 'Content-Length' will be ignored"，
        //    高并发下日志会被刷爆。所以这里跳过它（压缩后长度也变了，更不能带原值）。
        $res->status($response->status);
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'content-length') {
                continue;
            }
            $res->header((string) $name, (string) $value);
        }
        $res->end($body);
    }

    /** 下一条 Cookie（Swoole 的 cookie() 会把多条 Set-Cookie 正确拼接，不能用 header() 覆写） */
    public static function cookie(
        \Swoole\Http\Response $res,
        string $name,
        string $value,
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httponly = true,
    ): void {
        $res->cookie($name, $value, $expires, $path, $domain, $secure, $httponly);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function shouldCompress(int $status, string $body, array $headers, string $acceptEncoding): bool
    {
        if ($status < 200 || $status >= 300) {
            return false;
        }
        if (strlen($body) < self::COMPRESS_MIN_BYTES) {
            return false;
        }
        if (!str_contains(strtolower($acceptEncoding), 'gzip') || str_contains(strtolower($acceptEncoding), 'gzip;q=0')) {
            return false;
        }
        if (self::hasHeader($headers, 'content-encoding')) {
            return false;
        }
        $contentType = '';
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'content-type') {
                $contentType = (string) $value;
                break;
            }
        }
        return MimeTypes::isCompressible(strtolower($contentType));
    }

    /**
     * @param array<string, string> $headers
     */
    private static function hasHeader(array $headers, string $lowerName): bool
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === $lowerName) {
                return true;
            }
        }
        return false;
    }
}
