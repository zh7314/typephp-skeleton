<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * HTTP 请求值对象（不可变）。
 *
 * bin 模式下由 server 包的监听器适配 Swoole 请求后构造；开发期用 fromGlobals()。
 * 全部属性强类型 + readonly，符合 TypePHP 原生类型 lowering；不依赖任何第一方包。
 */
final class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $headers 键统一小写
     * @param array<string, string> $cookies
     * @param array<string, UploadedFileInterface> $files 键为表单字段名，多文件形如 `photos[0]`
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $headers = [],
        public readonly array $cookies = [],
        public readonly string $rawBody = '',
        public readonly string $clientIp = '',
        public readonly array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        /** @var array<string, string> $get */
        $get = array_map(strval(...), $_GET);
        /** @var array<string, string> $post */
        $post = array_map(strval(...), $_POST);
        /** @var array<string, string> $cookies */
        $cookies = array_map(strval(...), $_COOKIE);
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }
        return new self(
            method: (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            path: (string) ($_SERVER['PATH_INFO'] ?? parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH)),
            query: $get,
            post: $post,
            headers: $headers,
            cookies: $cookies,
            rawBody: (string) file_get_contents('php://input'),
            clientIp: (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        );
    }

    public function queryParam(string $name, string $default = ''): string
    {
        return $this->query[$name] ?? $default;
    }

    /** POST 优先，退回 GET（webman $request->param() 的对应物） */
    public function input(string $name, string $default = ''): string
    {
        return $this->post[$name] ?? $this->query[$name] ?? $default;
    }

    public function header(string $name, string $default = ''): string
    {
        $key = strtolower($name);
        return $this->headers[$key] ?? $default;
    }

    public function cookie(string $name, string $default = ''): string
    {
        return $this->cookies[$name] ?? $default;
    }

    public function isMethod(string $method): bool
    {
        return strtoupper($this->method) === strtoupper($method);
    }

    /** @return array<string, UploadedFileInterface> */
    public function files(): array
    {
        return $this->files;
    }

    public function file(string $name): ?UploadedFileInterface
    {
        return $this->files[$name] ?? null;
    }

    public function hasFile(string $name): bool
    {
        return isset($this->files[$name]);
    }
}
