<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

/**
 * HTTP 请求值对象。
 *
 * bin 模式下由骨架层（Swoole/多进程）填充构造；开发期 fromGlobals() 读取 SAPI。
 * 全部属性强类型 + readonly，符合 TypePHP 原生类型 lowering。
 */
final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        /** @var array<string, string> */
        public readonly array $query = [],
        /** @var array<string, string> */
        public readonly array $post = [],
        /** @var array<string, string> */
        public readonly array $headers = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        /** @var array<string, string> $get */
        $get = array_map(strval(...), $_GET);
        /** @var array<string, string> $post */
        $post = array_map(strval(...), $_POST);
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
        );
    }

    public function queryParam(string $name, string $default = ''): string
    {
        return $this->query[$name] ?? $default;
    }
}
