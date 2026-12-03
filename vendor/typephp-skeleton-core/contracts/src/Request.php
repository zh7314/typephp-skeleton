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
     * JSON body 的惰性解析结果（进程内缓存，幂等）。
     *
     * 不是 readonly：它只是「同一份 rawBody 的派生视图」，解析一次后复用。
     * 后台兼容层一个请求里可能调十几次 `AdminInput::get/int/group`（监控页 12 次），
     * 没有这层缓存就是同一份 body 被 json_decode + 递归压平十几遍。
     *
     * @var array<mixed>|null 解码后的原始结构；null = 非 JSON / 解析失败
     */
    private ?array $jsonBodyRaw = null;

    /** 是否已经尝试解析过（用于区分「未解析」与「解析结果为非 JSON」） */
    private bool $jsonBodyParsed = false;

    /** @var array<string, string>|null 压平后的缓存 */
    private ?array $flattenedBody = null;

    /** 原始请求体缓存（惰性来源解析后落这里；构造时已有值就直接用，不再问来源） */
    private ?string $bodyCache = null;

    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $headers 键统一小写
     * @param array<string, string> $cookies
     * @param array<string, UploadedFileInterface> $files 键为表单字段名，多文件形如 `photos[0]`
     * @param string $rawBody 已拿到的原始体；生产链路由 `$bodyProvider` 惰性提供，这里留空
     * @param RequestBodyProviderInterface|null $bodyProvider 惰性体来源（Swoole 请求用），见 `body()`
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $headers = [],
        public readonly array $cookies = [],
        string $rawBody = '',
        public readonly string $clientIp = '',
        public readonly array $files = [],
        private readonly ?RequestBodyProviderInterface $bodyProvider = null,
    ) {
        $this->bodyCache = $rawBody === '' ? null : $rawBody;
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

    /**
     * 原始请求体（惰性）。
     *
     * 第一次调用时才向 `$bodyProvider` 要，结果缓存到本对象；没有 provider（构造时给了值、
     * 或 `fromGlobals()`）就直接返回已有值。大上传请求只要不读 body，就不会产生那份整包拷贝。
     *
     * ⚠️ 这是**读原始体**的唯一入口。原来的 `$request->rawBody` 属性已删除（无法惰性化），
     *    改成方法调用是为了保留「每次读都返回同一份」的语义。
     */
    public function body(): string
    {
        if ($this->bodyCache !== null) {
            return $this->bodyCache;
        }
        if ($this->bodyProvider === null) {
            return $this->bodyCache = '';
        }

        return $this->bodyCache = $this->bodyProvider->body();
    }

    /**
     * `application/json` 请求体的原始解码结构（惰性，缓存到本对象）。
     *
     * @return array<mixed>|null null = 空 body / 非 JSON / 解析失败
     */
    public function jsonBody(): ?array
    {
        if ($this->jsonBodyParsed) {
            return $this->jsonBodyRaw;
        }

        $this->jsonBodyParsed = true;
        $body = trim($this->body());
        if ($body === '' || ($body[0] !== '{' && $body[0] !== '[')) {
            return $this->jsonBodyRaw = null;
        }

        $decoded = json_decode($body, true);

        return $this->jsonBodyRaw = is_array($decoded) ? $decoded : null;
    }

    /**
     * `application/json` 请求体 → 压平的 `参数名 => 字符串`（惰性解析，缓存到本对象）。
     *
     * 语义与后台兼容层一致（原 `Support\AdminInput::jsonBody()`）：
     * 嵌套对象/数组压平成 `a[b]`；`null` 丢弃；`bool` 转 `"1"`/`"0"`；其余标量转字符串。
     * 非 JSON（空 body、form 已解析、数组字面量）返回空数组。
     *
     * @return array<string, string>
     */
    public function flattenedJsonBody(): array
    {
        if ($this->flattenedBody !== null) {
            return $this->flattenedBody;
        }

        $raw = $this->jsonBody();

        return $this->flattenedBody = $raw === null ? [] : self::flattenBody($raw);
    }

    /**
     * @param array<mixed> $raw
     * @return array<string, string>
     */
    private static function flattenBody(array $raw, string $prefix = ''): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . (string) $key . ']';
            if (is_array($value)) {
                foreach (self::flattenBody($value, $name) as $k => $v) {
                    $out[$k] = $v;
                }
                continue;
            }
            if ($value === null) {
                continue;
            }
            if (is_bool($value)) {
                $out[$name] = $value ? '1' : '0';
                continue;
            }
            $out[$name] = is_scalar($value) ? (string) $value : '';
        }

        return $out;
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
