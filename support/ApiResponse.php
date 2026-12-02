<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Contracts\Response;

/**
 * 后台兼容层的统一响应（Z1，照抄 webman 版契约）。
 *
 * 三条不能改的约定（docs §12.1）：
 * 1. **HTTP 状态恒 200**：成功失败都 200，前端只看 body.code；按 HTTP 码判定会全线失效。
 * 2. **body 形如 `{"code":200,"msg":"success","data":...}`**：不是框架原生的 `{code:0,data}`。
 * 3. **分页出参 `{"count":N,"list":[...]}`**：不是 `total/items/pages`。
 *
 * 为什么单独一个类而不是塞进 `Contracts\Response`：原生 REST 语义（HTTP 码表意）
 * 已经被 `/api/cms/*` 用着，两套契约必须并存；兼容层只在 Z 层内使用。
 */
final class ApiResponse
{
    public const CODE_OK = 200;

    public const CODE_BAD = 400;

    public const CODE_NOT_FOUND = 404;

    public const CODE_ERROR = 500;

    public static function ok(mixed $data = null, string $msg = 'success'): Response
    {
        return self::envelope(self::CODE_OK, $msg, $data);
    }

    public static function fail(string $msg, int $code = self::CODE_BAD, mixed $data = null): Response
    {
        return self::envelope($code, $msg, $data);
    }

    /** 分页体：`{"code":200,"msg":"success","data":{"count":N,"list":[...]}}` */
    public static function page(array $list, int $count): Response
    {
        return self::ok(['count' => $count, 'list' => $list]);
    }

    public static function notFound(string $msg): Response
    {
        return self::envelope(self::CODE_NOT_FOUND, $msg, null);
    }

    private static function envelope(int $code, string $msg, mixed $data): Response
    {
        $body = json_encode(
            ['code' => $code, 'msg' => $msg, 'data' => $data],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($body === false) {
            // 数据里混进了资源句柄 / 递归结构：宁可回一条可读错误，也不要 500 空体
            $body = '{"code":500,"msg":"response encode failed","data":null}';
        }

        return new Response(status: 200, body: $body);
    }
}
