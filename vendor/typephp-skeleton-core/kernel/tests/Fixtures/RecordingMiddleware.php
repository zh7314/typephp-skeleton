<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel\Tests\Fixtures;

use TypePhpSkeleton\Contracts\MiddlewareInterface;
use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;

/** 记录型中间件基类：把「进入 / 返回」写进静态数组，供断言中间件顺序 */
abstract class RecordingMiddleware implements MiddlewareInterface
{
    /** @var array<int, string> */
    public static array $log = [];

    abstract public static function label(): string;

    public function process(Request $request, callable $handler): Response
    {
        self::$log[] = static::label() . ':in';
        $response = $handler($request);
        self::$log[] = static::label() . ':out';
        return $response;
    }
}
