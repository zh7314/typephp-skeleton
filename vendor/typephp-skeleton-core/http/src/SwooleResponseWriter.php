<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http;

use TypePhpSkeleton\Contracts\Response;

/**
 * 框架 Response → Swoole 响应（唯一允许出现 Swoole 类型的边界之一）。
 *
 * 负责：状态码、响应头、Content-Length、gzip 协商压缩、Cookie 下发。
 * 压缩策略：状态 200–299、响应体 ≥ 1KB、客户端接受 gzip、类型在白名单内、且未自带 Content-Encoding。
 *
 * 静态文件走 `Swoole\Http\Response::sendfile()`：文件内容不进 PHP 堆，由内核在 socket 上直传
 * （等价 webman `Response::withFile()` / hyperf `Response::sendfile()`）。
 * sendfile 与 gzip 天然互斥——压缩必须先把内容读进内存，而这里 body 为空、文件交给内核，
 * 所以 `shouldCompress()` 对文件响应恒为 false（body 长度为 0），不需要额外分支判断。
 */
final class SwooleResponseWriter
{
    /**
     * 压缩阈值（字节）。
     *
     * 1KB 太小：`gzencode` 是同步 CPU、不可抢占，几 KB 的 JSON 压缩 0.3–1ms 里
     * 同进程所有协程都停摆，省下的带宽抵不上延迟。8KB 起才划得来；
     * 生产环境更推荐把压缩交给前置 nginx（`gzip on`），应用层直接关。
     */
    public const COMPRESS_MIN_BYTES = 8192;
    public const COMPRESS_LEVEL = 5;

    public static function write(\Swoole\Http\Response $res, Response $response, string $acceptEncoding = ''): void
    {
        $headers = $response->headers;
        $body = $response->body;
        $file = $response->file;

        if ($file === null && self::shouldCompress($response->status, $body, $headers, $acceptEncoding)) {
            $compressed = gzencode($body, self::COMPRESS_LEVEL);
            if ($compressed !== false) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
                $headers['Vary'] = 'Accept-Encoding';
            }
        }

        // ⚠️ 不要自己写 Content-Length：Swoole 的 `end($body)` / `sendfile()` 会按实际长度自动补，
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

        if ($file !== null) {
            // 零拷贝直出。sendfile 失败（文件在响应前被删/权限变化）时降级为 404，
            // 而不是让 Swoole 抛异常把整个请求打成 500。
            if (@$res->sendfile($file) === false) {
                $res->status(404);
                $res->end('static file not found');
            }
            return;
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
