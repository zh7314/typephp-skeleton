<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

/**
 * HTTP 响应值对象 + 常用构造器。
 */
final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status = 200,
        public readonly string $body = '',
        /** @var array<string, string> */
        public readonly array $headers = ['Content-Type' => 'application/json; charset=utf-8'],
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(
            status: $status,
            body: json_encode(['code' => 0, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    public static function error(string $message, int $status = 500): self
    {
        return new self(
            status: $status,
            body: json_encode(['code' => $status, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self(status: $status, body: $body, headers: ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** 静态文件响应（相对运行根目录的路径；dist 便携包内即 ./public 下资源） */
    public static function file(string $path, string $contentType = 'application/octet-stream'): self
    {
        if (!is_file($path)) {
            return self::error('static file not found: ' . $path, 404);
        }
        $content = (string) file_get_contents($path);
        return new self(
            status: 200,
            body: $content,
            headers: [
                'Content-Type' => $contentType,
                'Content-Length' => (string) strlen($content),
            ],
        );
    }
}
