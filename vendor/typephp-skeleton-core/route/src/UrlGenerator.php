<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route;

/**
 * 具名路由反查（`UrlGenerator::route('user.show', ['id' => 7])`）。
 *
 * 生成规则与编译规则对称：按模板逐字符解析，遇到可选段 `[...]` 时先尝试填充，
 * 段内所有变量都取到值才拼进 URL，否则整段省略；必填参数缺失抛 `MissingRouteParameterException`。
 * 参数值统一 `rawurlencode`，避免中文/空格路由变量拼出非法 URL。
 */
final class UrlGenerator
{
    private function __construct(private readonly RouteCollector $collector)
    {
    }

    public static function fromCollector(RouteCollector $collector): self
    {
        return new self($collector);
    }

    /**
     * @param array<string, string|int|float> $params
     */
    public function route(string $name, array $params = []): string
    {
        $route = $this->collector->routeByName($name);
        if ($route === null) {
            throw new RouteNotFoundException('route not found: ' . $name);
        }
        $values = [];
        foreach ($params as $key => $value) {
            $values[(string) $key] = (string) $value;
        }
        return self::generate($route->path, $values);
    }

    public function has(string $name): bool
    {
        return $this->collector->routeByName($name) !== null;
    }

    /**
     * @param array<string, string> $params
     */
    public static function generate(string $path, array $params): string
    {
        /** @var array<int, string> $buffers */
        $buffers = [''];
        /** @var array<int, bool> $satisfied 该层是否所有变量都取到值 */
        $satisfied = [true];
        $length = strlen($path);
        $i = 0;

        while ($i < $length) {
            $char = $path[$i];

            if ($char === '[') {
                $buffers[] = '';
                $satisfied[] = true;
                $i++;
                continue;
            }

            if ($char === ']') {
                if (count($buffers) === 1) {
                    $buffers[0] .= ']';
                    $i++;
                    continue;
                }
                $inner = array_pop($buffers);
                $ok = array_pop($satisfied);
                $last = count($buffers) - 1;
                if ($ok) {
                    $buffers[$last] .= $inner;
                }
                $i++;
                continue;
            }

            if ($char === '{') {
                $end = strpos($path, '}', $i);
                if ($end === false) {
                    $buffers[count($buffers) - 1] .= substr($path, $i);
                    break;
                }
                $body = substr($path, $i + 1, $end - $i - 1);
                $colon = strpos($body, ':');
                $name = $colon === false ? $body : substr($body, 0, $colon);
                $depth = count($buffers) - 1;
                if (isset($params[$name])) {
                    $buffers[$depth] .= rawurlencode($params[$name]);
                } else {
                    $satisfied[$depth] = false;
                }
                $i = $end + 1;
                continue;
            }

            $buffers[count($buffers) - 1] .= $char;
            $i++;
        }

        while (count($buffers) > 1) {
            $inner = array_pop($buffers);
            $ok = array_pop($satisfied);
            $last = count($buffers) - 1;
            if ($ok) {
                $buffers[$last] .= $inner;
            }
        }

        $result = $buffers[0];
        if ($satisfied[0] === false) {
            throw new MissingRouteParameterException('missing route parameter for: ' . $path);
        }
        return $result;
    }
}
