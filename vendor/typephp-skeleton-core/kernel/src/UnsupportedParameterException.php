<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel;

use RuntimeException;

/** 控制器形参声明了本项目不支持的依赖类型（依赖注入留给 A7 容器） */
final class UnsupportedParameterException extends RuntimeException
{
}
