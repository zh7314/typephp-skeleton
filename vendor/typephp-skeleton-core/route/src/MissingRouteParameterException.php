<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Route;

use RuntimeException;

/** 必填路径参数缺失（可选段内的参数缺失不抛，整段省略） */
final class MissingRouteParameterException extends RuntimeException
{
}
