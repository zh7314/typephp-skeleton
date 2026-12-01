<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cors;

use TypePhpSkeleton\Config\Repository;

/**
 * CORS 策略：纯计算，不碰请求/响应对象，便于单测与复用。
 *
 * 三条容易踩的规范细节：
 * 1. `Access-Control-Allow-Origin: *` 与 `Allow-Credentials: true` **不能同时出现**，
 *    带凭据时必须回显具体 origin（否则浏览器直接拒绝整个响应）。
 * 2. 回显 origin（非 `*`）时必须带 `Vary: Origin`，否则中间缓存会把 A 站的响应喂给 B 站。
 * 3. 通配子域 `*.example.com` 只能匹配 `<host>.example.com`，不能让 `evil-example.com` 命中——
 *    所以比较的是 `.example.com` 后缀且要求前缀非空。
 */
final class CorsPolicy
{
    /** @var array<int, string> 允许的 origin，支持 `*`、精确 origin、`*.example.com`、`https://*.example.com` */
    private readonly array $origins;

    /** @var array<int, string> 已统一大写 */
    private readonly array $methods;

    /** @var array<int, string> 允许的请求头；写 `*` 表示回显浏览器请求的头 */
    private readonly array $headers;

    /** @var array<int, string> */
    private readonly array $exposeHeaders;

    /**
     * @param array<int, string> $origins
     * @param array<int, string> $methods
     * @param array<int, string> $headers
     * @param array<int, string> $exposeHeaders
     */
    public function __construct(
        array $origins = [],
        array $methods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        array $headers = [],
        array $exposeHeaders = [],
        private readonly bool $credentials = false,
        private readonly int $maxAge = 86400,
        private readonly bool $enabled = true,
    ) {
        $this->origins = $origins;
        $this->headers = $headers;
        $this->exposeHeaders = $exposeHeaders;

        // 不用 array_map('strtoupper', ...)：TypePHP 对「字符串 callable」的 lowering 不完整
        $upper = [];
        foreach ($methods as $method) {
            $upper[] = strtoupper($method);
        }
        $this->methods = $upper;
    }

    /** 从 `Config\Cors`（含 `TYPEPHP_SKELETON_CORS_*` 覆盖）装配 */
    public static function fromConfig(): self
    {
        return new self(
            (array) Repository::get('cors.origins', []),
            (array) Repository::get('cors.methods', []),
            (array) Repository::get('cors.headers', []),
            (array) Repository::get('cors.expose_headers', []),
            (bool) Repository::get('cors.credentials', false),
            (int) Repository::get('cors.max_age', 86400),
            (bool) Repository::get('cors.enabled', true),
        );
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function allowsCredentials(): bool
    {
        return $this->credentials;
    }

    /** @return array<int, string> */
    public function methods(): array
    {
        return $this->methods;
    }

    public function allowsOrigin(string $origin): bool
    {
        if ($origin === '') {
            return false;
        }
        foreach ($this->origins as $pattern) {
            if (self::matches($pattern, $origin)) {
                return true;
            }
        }

        return false;
    }

    public function allowsMethod(string $method): bool
    {
        return in_array(strtoupper($method), $this->methods, true);
    }

    /**
     * `Access-Control-Allow-Origin` 的值；未放行返回 null。
     */
    public function allowOriginValue(string $origin): ?string
    {
        if (!$this->allowsOrigin($origin)) {
            return null;
        }
        if (!$this->credentials && $this->hasBareWildcard()) {
            return '*';
        }

        return $origin;
    }

    /**
     * 实际（非预检）响应要补的头；未放行返回空数组。
     *
     * @return array<string, string>
     */
    public function responseHeaders(string $origin): array
    {
        $allowOrigin = $this->allowOriginValue($origin);
        if ($allowOrigin === null) {
            return [];
        }

        $headers = [
            'Access-Control-Allow-Origin' => $allowOrigin,
            'Vary' => 'Origin',
        ];
        if ($this->credentials) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }
        if ($this->exposeHeaders !== []) {
            $headers['Access-Control-Expose-Headers'] = implode(', ', $this->exposeHeaders);
        }

        return $headers;
    }

    /**
     * 预检响应要补的头。
     *
     * origin 不在白名单、或请求方法不在允许列表时，**只回 Vary**：不给 `Allow-Origin`，
     * 浏览器自然拦截；服务端不返回 403 是为了不把策略细节暴露给非授权站点。
     *
     * @return array<string, string>
     */
    public function preflightHeaders(string $origin, string $method, string $requestedHeaders = ''): array
    {
        $vary = 'Access-Control-Request-Method, Access-Control-Request-Headers';
        $allowOrigin = $this->allowOriginValue($origin);
        if ($allowOrigin === null || !$this->allowsMethod($method)) {
            return ['Vary' => $vary];
        }

        $headers = [
            'Access-Control-Allow-Origin' => $allowOrigin,
            'Access-Control-Allow-Methods' => implode(', ', $this->methods),
            'Access-Control-Max-Age' => (string) $this->maxAge,
            'Vary' => 'Origin, ' . $vary,
        ];

        if ($this->headers === ['*']) {
            if ($requestedHeaders !== '') {
                $headers['Access-Control-Allow-Headers'] = $requestedHeaders;
            }
        } elseif ($this->headers !== []) {
            $headers['Access-Control-Allow-Headers'] = implode(', ', $this->headers);
        }

        if ($this->credentials) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        return $headers;
    }

    private function hasBareWildcard(): bool
    {
        return in_array('*', $this->origins, true);
    }

    private static function matches(string $pattern, string $origin): bool
    {
        if ($pattern === '*') {
            return true;
        }
        if (strcasecmp($pattern, $origin) === 0) {
            return true;
        }

        $patternScheme = '';
        $patternHost = $pattern;
        $sep = strpos($pattern, '://');
        if ($sep !== false) {
            $patternScheme = substr($pattern, 0, $sep);
            $patternHost = substr($pattern, $sep + 3);
        }

        if (!str_starts_with($patternHost, '*.')) {
            return false;
        }

        $originScheme = '';
        $originHost = $origin;
        $osep = strpos($origin, '://');
        if ($osep !== false) {
            $originScheme = substr($origin, 0, $osep);
            $originHost = substr($origin, $osep + 3);
        }

        if ($patternScheme !== '' && strcasecmp($patternScheme, $originScheme) !== 0) {
            return false;
        }

        $colon = strpos($originHost, ':');
        if ($colon !== false) {
            $originHost = substr($originHost, 0, $colon);
        }

        $suffix = strtolower(substr($patternHost, 1)); // '.example.com'
        $host = strtolower($originHost);

        return strlen($host) > strlen($suffix) && str_ends_with($host, $suffix);
    }
}
