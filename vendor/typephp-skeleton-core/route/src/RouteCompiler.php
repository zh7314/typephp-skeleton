<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route;

/**
 * 路径编译：把 webman 风格的路由模板编译成正则 + 变量表，注册期只做一次。
 *
 * 支持的语法（与 webman / Laravel 兼容）：
 * - 静态段：`/user/list`
 * - 必填参数：`/user/{id}`
 * - 带正则约束：`/user/{id:\d+}`、`/file/{path:.+}`
 * - 可选段：`/user[/{id}]`、`/user/{id}[/{tab:edit|view}]`，允许嵌套
 *
 * 编译产物：
 * - `regex`：`#^/user/(\d+)(?:/(edit|view))?$#`，捕获组顺序与 `variables` 一一对应
 * - `variables`：`['id', 'tab']`
 * - `static`：无变量时为 true，此时可直接走精确索引，不跑正则
 *
 * ⚠️ 不要用 `preg_replace_callback` 之类带闭包的回调在注册期做编译：TypePHP 对闭包的支持有限，
 *    这里全部用下标遍历 + 字符串拼接实现，编译期就能确定下来。
 */
final class RouteCompiler
{
    /**
     * @return array{regex: string, variables: array<int, string>, static: bool}
     */
    public static function compile(string $path): array
    {
        $state = self::parse($path);
        return [
            'regex' => '#^' . $state['pattern'] . '$#',
            'variables' => $state['variables'],
            'static' => $state['static'],
        ];
    }

    /**
     * @return array{pattern: string, variables: array<int, string>, static: bool}
     */
    private static function parse(string $path): array
    {
        /** @var array<int, string> $buffers 每层（可选段）一个缓冲区 */
        $buffers = [''];
        /** @var array<int, string> $variables */
        $variables = [];
        $static = true;
        $length = strlen($path);
        $i = 0;

        while ($i < $length) {
            $char = $path[$i];

            if ($char === '[') {
                $buffers[] = '';
                $i++;
                continue;
            }

            if ($char === ']') {
                if (count($buffers) === 1) {
                    // 语法错误：多余的 ']'，按字面量处理，避免静默吞掉
                    $buffers[0] .= preg_quote($char, '#');
                    $i++;
                    continue;
                }
                $inner = array_pop($buffers);
                $last = count($buffers) - 1;
                $buffers[$last] .= '(?:' . $inner . ')?';
                $i++;
                continue;
            }

            if ($char === '{') {
                $end = strpos($path, '}', $i);
                if ($end === false) {
                    $buffers[count($buffers) - 1] .= preg_quote(substr($path, $i), '#');
                    break;
                }
                $body = substr($path, $i + 1, $end - $i - 1);
                $colon = strpos($body, ':');
                if ($colon === false) {
                    $name = $body;
                    $constraint = '[^/]+';
                } else {
                    $name = substr($body, 0, $colon);
                    $constraint = substr($body, $colon + 1);
                    if ($constraint === '') {
                        $constraint = '[^/]+';
                    }
                }
                $variables[] = $name;
                $static = false;
                // 约束是用户给的正则片段：'#' 是分隔符，未转义会让整条正则失效，这里补上转义
                if (str_contains($constraint, '#')) {
                    $constraint = str_replace('#', '\\#', $constraint);
                }
                $buffers[count($buffers) - 1] .= '(' . $constraint . ')';
                $i = $end + 1;
                continue;
            }

            $buffers[count($buffers) - 1] .= preg_quote($char, '#');
            $i++;
        }

        // 未闭合的 '['：把剩余层拼回去，保持可用而不是抛错
        while (count($buffers) > 1) {
            $inner = array_pop($buffers);
            $last = count($buffers) - 1;
            $buffers[$last] .= '(?:' . $inner . ')?';
        }

        return ['pattern' => $buffers[0], 'variables' => $variables, 'static' => $static];
    }
}
