<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel\Tests\Fixtures;

final class GlobalMiddleware extends RecordingMiddleware
{
    public static function label(): string
    {
        return 'global';
    }
}
