<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/**
 * 异常处理器（管道第 ⑩ 步）：把管道里抛出的异常统一转成 JSON 错误响应。
 *
 * debug 开关来自 `Config\App::DEBUG`（构造时传入，常驻进程下不重复读配置）：
 * - debug=true：返回异常类、message、file:line、trace 前 10 帧——只在本机开发用；
 * - debug=false：只回 `{"code":500,"message":"internal server error"}`，细节进 `error_log`。
 *
 * 语义映射：路由参数缺失 / 签名不支持 → 400；其余 → 500。
 */
final class ExceptionHandler
{
    public function __construct(private readonly bool $debug)
    {
    }

    public function handle(\Throwable $exception, Request $request): Response
    {
        $status = self::statusFor($exception);

        if ($this->debug) {
            $frames = [];
            $trace = $exception->getTrace();
            $limit = count($trace) < 10 ? count($trace) : 10;
            for ($i = 0; $i < $limit; $i++) {
                $frame = $trace[$i];
                $frames[] = (string) ($frame['file'] ?? '?') . ':' . (string) ($frame['line'] ?? '?')
                    . ' ' . (string) ($frame['class'] ?? '') . (string) ($frame['type'] ?? '') . (string) ($frame['function'] ?? '');
            }
            return new Response(
                status: $status,
                body: (string) json_encode([
                    'code' => $status,
                    'message' => $exception->getMessage(),
                    'exception' => get_class($exception),
                    'at' => $exception->getFile() . ':' . $exception->getLine(),
                    'request' => $request->method . ' ' . $request->path,
                    'trace' => $frames,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            );
        }

        error_log(sprintf(
            '[typephp-skeleton] %s %s -> %d %s: %s @ %s:%d',
            $request->method,
            $request->path,
            $status,
            get_class($exception),
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine()
        ));

        $message = $status === 400 ? 'bad request' : 'internal server error';
        return Response::error($message, $status);
    }

    public static function statusFor(\Throwable $exception): int
    {
        if ($exception instanceof UnsupportedParameterException) {
            return 400;
        }
        if ($exception instanceof \InvalidArgumentException) {
            return 400;
        }
        return 500;
    }
}
