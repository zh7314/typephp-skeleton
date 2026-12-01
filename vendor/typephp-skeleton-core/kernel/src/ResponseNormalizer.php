<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 返回值归一化（管道第 ⑨ 步）：
 * - `Response` 原样返回
 * - `array` → JSON（`{"code":0,"data":...}`，UTF-8 不转义）
 * - `string` → HTML
 * - 其它标量 / null → JSON 包装
 *
 * 控制器可以直接 `return ['id' => 1]` 或 `return '<h1>hi</h1>'`，不必自己构造 Response。
 */
final class ResponseNormalizer
{
    public static function normalize(mixed $value): Response
    {
        if ($value instanceof Response) {
            return $value;
        }
        if (is_array($value)) {
            return Response::json($value);
        }
        if (is_string($value)) {
            return Response::html($value);
        }
        return Response::json($value);
    }
}
