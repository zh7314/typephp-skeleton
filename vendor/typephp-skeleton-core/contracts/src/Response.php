<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * HTTP 响应值对象（不可变）+ 常用构造器。
 *
 * 响应体在构造时就确定，避免中间件/控制器之间共享可变状态。
 */
final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status = 200,
        public readonly string $body = '',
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

    public static function text(string $body, int $status = 200): self
    {
        return new self(status: $status, body: $body, headers: ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self(status: $status, body: '', headers: ['Location' => $location]);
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

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;
        return new self(status: $this->status, body: $this->body, headers: $headers);
    }

    public function withStatus(int $status): self
    {
        return new self(status: $status, body: $this->body, headers: $this->headers);
    }
}
