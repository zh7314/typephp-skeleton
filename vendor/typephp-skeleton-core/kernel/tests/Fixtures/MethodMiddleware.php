<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel\Tests\Fixtures;

final class MethodMiddleware extends RecordingMiddleware
{
    public static function label(): string
    {
        return 'method';
    }
}
