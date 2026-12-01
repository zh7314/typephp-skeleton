<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Http;

/**
 * 扩展名 → MIME 映射（纯静态表，不读系统 mime.types，AOT 下无外部文件依赖）。
 *
 * 用途：静态文件响应的 Content-Type、上传文件的落盘判定、压缩白名单。
 */
final class MimeTypes
{
    public const DEFAULT_MIME = 'application/octet-stream';

    /** @var array<string, string> */
    public const MAP = [
        'html' => 'text/html',
        'htm' => 'text/html',
        'css' => 'text/css',
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'json' => 'application/json',
        'map' => 'application/json',
        'xml' => 'application/xml',
        'txt' => 'text/plain',
        'md' => 'text/markdown',
        'csv' => 'text/csv',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'bmp' => 'image/bmp',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
        'gz' => 'application/gzip',
        'tar' => 'application/x-tar',
        '7z' => 'application/x-7z-compressed',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'wasm' => 'application/wasm',
        'sql' => 'application/sql',
        'atom' => 'application/atom+xml',
        'rss' => 'application/rss+xml',
    ];

    /** 适合 gzip 的类型（文本类；图片/字体/压缩包不再二次压缩） */
    private const COMPRESSIBLE_PREFIXES = ['text/', 'application/json', 'application/xml', 'application/javascript', 'image/svg+xml', 'application/sql'];

    public static function get(string $extension, string $default = self::DEFAULT_MIME): string
    {
        $ext = strtolower(ltrim($extension, '.'));
        return self::MAP[$ext] ?? $default;
    }

    public static function guess(string $filename, string $default = self::DEFAULT_MIME): string
    {
        $dot = strrpos($filename, '.');
        if ($dot === false) {
            return $default;
        }
        return self::get(substr($filename, $dot + 1), $default);
    }

    /** 文本类 MIME 追加 charset=utf-8；二进制类原样返回 */
    public static function withCharset(string $mime, string $charset = 'utf-8'): string
    {
        if (str_starts_with($mime, 'text/') || $mime === 'application/json' || str_contains($mime, 'xml')) {
            return $mime . '; charset=' . $charset;
        }
        return $mime;
    }

    public static function isCompressible(string $mime): bool
    {
        foreach (self::COMPRESSIBLE_PREFIXES as $prefix) {
            if (str_starts_with($mime, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
