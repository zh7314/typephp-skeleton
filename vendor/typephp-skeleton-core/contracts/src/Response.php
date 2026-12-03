<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * HTTP 响应值对象（不可变）+ 常用构造器。
 *
 * 响应体在构造时就确定，避免中间件/控制器之间共享可变状态。
 *
 * `$file` 是「响应体在磁盘上」的零拷贝通道：给了它，`body` 必须为空，
 * 由写出层（Swoole 的 `sendfile()`）直接把文件描述符交给内核，不经过 PHP 内存。
 * 静态文件、下载接口都走这条；`php -S` 开发期由 kernel 自己 `readfile()` 兜底。
 */
final class Response
{
    /**
     * @param array<string, string> $headers
     * @param string|null $file 绝对路径；非 null 时忽略 `$body`
     */
    public function __construct(
        public readonly int $status = 200,
        public readonly string $body = '',
        public readonly array $headers = ['Content-Type' => 'application/json; charset=utf-8'],
        public readonly ?string $file = null,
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

    /**
     * 静态文件响应（磁盘路径，不读进内存）。
     *
     * 只接受**绝对路径**：这里不做 `realpath`，路径可信性由调用方（`StaticFile` 的越过检查、
     * 或控制器自己拼的固定路径）负责。文件不存在给 404，与原来语义一致。
     */
    public static function file(string $path, string $contentType = 'application/octet-stream'): self
    {
        if (!is_file($path)) {
            return self::error('static file not found: ' . $path, 404);
        }
        return new self(
            status: 200,
            body: '',
            headers: [
                'Content-Type' => $contentType,
                'Content-Length' => (string) filesize($path),
            ],
            file: $path,
        );
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;
        return new self(status: $this->status, body: $this->body, headers: $headers, file: $this->file);
    }

    public function withStatus(int $status): self
    {
        return new self(status: $status, body: $this->body, headers: $this->headers, file: $this->file);
    }
}
