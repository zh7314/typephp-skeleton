<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Kernel\Tests\Fixtures;

final class RouteMiddleware extends RecordingMiddleware
{
    public static function label(): string
    {
        return 'route';
    }
}
