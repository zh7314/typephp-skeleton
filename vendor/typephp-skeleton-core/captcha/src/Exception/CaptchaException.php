<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Captcha\Exception;

/**
 * 验证码配置/参数错误（C7）。
 *
 * 只用于「调用方写错了」的场景（未知类型、字符集为空），校验失败一律走 `CaptchaVerdict`，不抛异常。
 */
final class CaptchaException extends \RuntimeException
{
}
