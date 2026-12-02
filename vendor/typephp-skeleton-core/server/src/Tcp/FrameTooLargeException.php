<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tcp;

/** 单帧或缓冲超过上限：调用方应直接断开该连接。 */
final class FrameTooLargeException extends \RuntimeException
{
}
