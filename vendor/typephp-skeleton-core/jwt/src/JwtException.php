<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Jwt;

/**
 * JWT 编解码失败（格式错误、签名不匹配、过期等）。
 */
final class JwtException extends \RuntimeException
{
}
