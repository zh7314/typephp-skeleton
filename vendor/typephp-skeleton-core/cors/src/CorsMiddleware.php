<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Cors;

use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * CORS 中间件（全局中间件，放在最外层）。
 *
 * 行为：
 * - 没有 `Origin` 头（同源请求、curl、健康检查）→ **零开销直接放行**，不产生任何头；
 * - 预检（`OPTIONS` + 带 `Access-Control-Request-Method`）→ 直接回 **204**，不进路由；
 *   未放行的 origin/方法只回 `Vary`，不下发 `Allow-Origin`；
 * - 实际请求 → 先 `$handler()` 拿响应，再补 CORS 头（含 `Vary` 合并，不覆盖已有值）。
 *
 * 预检能短路的前提是它挂在**全局中间件**上（在路由匹配之前）；挂在路由级则 OPTIONS 会先 405。
 */
final class CorsMiddleware implements MiddlewareInterface
{
    public function __construct(private ?CorsPolicy $policy = null)
    {
    }

    public function process(Request $request, callable $handler): Response
    {
        $policy = $this->policy;
        if ($policy === null) {
            $policy = CorsPolicy::fromConfig();
            $this->policy = $policy;
        }

        if (!$policy->enabled()) {
            return $handler($request);
        }

        $origin = $request->header('Origin');
        if ($origin === '') {
            return $handler($request);
        }

        $requestedMethod = $request->header('Access-Control-Request-Method');
        if ($request->isMethod('OPTIONS') && $requestedMethod !== '') {
            // 204 必须是空 body；headers 显式清空，避免带上 Response 默认的 Content-Type
            $response = new Response(204, '', []);
            $headers = $policy->preflightHeaders(
                $origin,
                $requestedMethod,
                $request->header('Access-Control-Request-Headers')
            );
            foreach ($headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }

            return $response;
        }

        $response = $handler($request);

        $headers = $policy->responseHeaders($origin);
        if ($headers === []) {
            return $response;
        }

        $vary = $headers['Vary'] ?? '';
        unset($headers['Vary']);
        $existingVary = $response->headers['Vary'] ?? '';
        $mergedVary = self::mergeVary($existingVary, $vary);

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        if ($mergedVary !== '') {
            $response = $response->withHeader('Vary', $mergedVary);
        }

        return $response;
    }

    /** `Vary` 是逗号分隔集合，重复添加会让缓存判定错乱；这里按 token 去重合并。 */
    private static function mergeVary(string $existing, string $extra): string
    {
        $tokens = [];
        foreach ([$existing, $extra] as $part) {
            if ($part === '') {
                continue;
            }
            foreach (explode(',', $part) as $token) {
                $token = trim($token);
                if ($token === '') {
                    continue;
                }
                foreach ($tokens as $known) {
                    if (strcasecmp($known, $token) === 0) {
                        continue 2;
                    }
                }
                $tokens[] = $token;
            }
        }

        return implode(', ', $tokens);
    }
}
