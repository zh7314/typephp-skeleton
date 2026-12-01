<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Http\MimeTypes;

/**
 * 静态文件直出（管道第 ① 步）：命中 `public/` 下的真实文件就直接返回，不进入路由。
 *
 * 安全规则（顺序不能换）：
 * 1. 只处理 GET / HEAD；
 * 2. URL 解码后拒绝任何 `..` 段、反斜杠、`\0`——直接给 404，不做「修正后继续」；
 * 3. `realpath()` 后必须仍在 `public/` 根之内（防符号链接逃逸）；
 * 4. 目录、非文件 → 交回路由（返回 null）。
 *
 * 缓存：`ETag` 用 `W/"<size>-<mtime>"`（不读文件内容，零 IO）；`If-None-Match` 命中或
 * `If-Modified-Since` 不早于 mtime 时返回 304 且不带 body。
 */
final class StaticFile
{
    public function __construct(private readonly string $root)
    {
    }

    public function handle(Request $request): ?Response
    {
        $method = strtoupper($request->method);
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }

        $path = $request->path;
        if ($path === '/' || $path === '') {
            return null;
        }

        // 快速排除：末段没有扩展名的路径肯定不是静态文件（/api/test/random、/doctor…），
        // 直接跳过一次 realpath + stat（压测实测这一步在热路径上不便宜）。
        if (!self::looksLikeFile($path)) {
            return null;
        }

        $decoded = urldecode($path);
        if (self::isSuspicious($decoded)) {
            return Response::error('not found: ' . $path, 404);
        }

        $root = realpath($this->root);
        if ($root === false) {
            return null;
        }
        $candidate = realpath($root . '/' . ltrim($decoded, '/'));
        if ($candidate === false || !is_file($candidate)) {
            return null;
        }
        if (!str_starts_with($candidate, $root . DIRECTORY_SEPARATOR)) {
            return Response::error('not found: ' . $path, 404);
        }

        return self::response($request, $candidate, $method);
    }

    private static function response(Request $request, string $file, string $method): Response
    {
        $size = (int) filesize($file);
        $mtime = (int) filemtime($file);
        $etag = 'W/"' . $size . '-' . $mtime . '"';
        $mime = MimeTypes::withCharset(MimeTypes::guess($file));

        $headers = [
            'Content-Type' => $mime,
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT',
            'Cache-Control' => 'public, max-age=0, must-revalidate',
        ];

        if (self::notModified($request, $etag, $mtime)) {
            return new Response(304, '', $headers);
        }

        if ($method === 'HEAD') {
            $headers['Content-Length'] = (string) $size;
            return new Response(200, '', $headers);
        }

        $content = (string) file_get_contents($file);
        return new Response(200, $content, $headers);
    }

    private static function notModified(Request $request, string $etag, int $mtime): bool
    {
        $ifNoneMatch = trim($request->header('if-none-match'));
        if ($ifNoneMatch !== '') {
            return $ifNoneMatch === $etag || $ifNoneMatch === '*';
        }
        $ifModifiedSince = trim($request->header('if-modified-since'));
        if ($ifModifiedSince !== '') {
            $since = strtotime($ifModifiedSince);
            if ($since !== false && $mtime <= $since) {
                return true;
            }
        }
        return false;
    }

    /**
     * 末段是否带扩展名。只用来做「快速排除」，不保证文件真的存在——
     * 真正的存在性与越界判断仍在 realpath 之后。
     */
    public static function looksLikeFile(string $path): bool
    {
        $trimmed = rtrim($path, '/');
        $slash = strrpos($trimmed, '/');
        $last = $slash === false ? $trimmed : substr($trimmed, $slash + 1);
        $dot = strrpos($last, '.');
        if ($dot === false || $dot === 0) {
            return false;
        }
        return strlen($last) > $dot + 1;
    }

    /** 路径穿越 / 空字节 / 反斜杠 一律拒绝 */    public static function isSuspicious(string $path): bool
    {
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            return true;
        }
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '..') {
                return true;
            }
        }
        return false;
    }
}
