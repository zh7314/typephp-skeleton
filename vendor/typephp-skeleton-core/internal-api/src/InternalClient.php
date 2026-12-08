<?php

declare(strict_types=1);

namespace TypePhpSkeleton\InternalApi;

use TypePhpSkeleton\Config\Repository;

/**
 * 服务间内部 HTTP 客户端（gateway → app worker）。
 *
 * 约束：
 * - 只在协程内用 Swoole 协程客户端（不阻塞事件循环）；CLI/单测下退化为 curl；
 * - 每个请求带 `X-Internal-Token` 与 `X-Trace-Id`，便于审计与链路排查；
 * - 多地址按顺序尝试，前一个网络失败才换下一个；拿到 HTTP 响应（含 4xx/5xx）即停止。
 */
final class InternalClient
{
    public const HEADER_TOKEN = 'X-Internal-Token';
    public const HEADER_TRACE = 'X-Trace-Id';

    /**
     * @param array<int, string> $baseUrls
     */
    public function __construct(
        private readonly array $baseUrls,
        private readonly string $token,
        private readonly float $timeoutSeconds,
    ) {
    }

    public static function fromConfig(): InternalClient
    {
        $urls = [];
        $raw = Repository::get('socket.internal_urls', []);
        if (is_array($raw)) {
            foreach ($raw as $url) {
                if (is_string($url) && trim($url) !== '') {
                    $urls[] = rtrim(trim($url), '/');
                }
            }
        }

        return new InternalClient(
            $urls,
            (string) Repository::get('socket.internal_token', ''),
            max(0.1, (float) Repository::get('socket.internal_timeout', 1.0)),
        );
    }

    /**
     * 依次尝试所有地址；全部网络失败返回 null。
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function post(string $path, array $payload): ?array
    {
        foreach ($this->baseUrls as $baseUrl) {
            $result = $this->postTo($baseUrl, $path, $payload);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function postTo(string $baseUrl, string $path, array $payload): ?array
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return null;
        }

        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        $traceId = bin2hex(random_bytes(8));

        return self::inCoroutine()
            ? $this->postViaCoroutine($url, $json, $traceId)
            : $this->postViaCurl($url, $json, $traceId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function postViaCoroutine(string $url, string $body, string $traceId): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $host = $parts['host'] ?? '';
        $scheme = $parts['scheme'] ?? 'http';
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $path = $parts['path'] ?? '/';
        $query = $parts['query'] ?? '';
        if (!is_string($host) || $host === '' || !is_int($port) || !is_string($path)) {
            return null;
        }
        if (is_string($query) && $query !== '') {
            $path .= '?' . $query;
        }

        $client = new \Swoole\Coroutine\Http\Client($host, $port, $scheme === 'https');
        $client->set(['timeout' => $this->timeoutSeconds]);
        $client->setHeaders($this->headers($traceId));

        $ok = $client->post($path, $body);
        $status = $client->statusCode;
        $responseBody = $client->body;
        $client->close();

        if (!$ok || $status < 200 || $status >= 300 || !is_string($responseBody)) {
            return null;
        }

        return self::decode($responseBody);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function postViaCurl(string $url, string $body, string $traceId): ?array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        $headerLines = [];
        foreach ($this->headers($traceId) as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->timeoutSeconds * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($this->timeoutSeconds * 1000),
        ]);

        $result = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($result) || $status < 200 || $status >= 300) {
            return null;
        }

        return self::decode($result);
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $traceId): array
    {
        return [
            'Content-Type' => 'application/json; charset=utf-8',
            self::HEADER_TOKEN => $this->token,
            self::HEADER_TRACE => $traceId,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decode(string $body): ?array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    private static function inCoroutine(): bool
    {
        return extension_loaded('swoole') && \Swoole\Coroutine::getCid() > 0;
    }
}
