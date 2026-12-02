<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Event\Tests\Fixtures;

use TypePhpSkeleton\Event\Event;

final class TestEvent extends Event
{
    /** @var array<int, string> */
    public array $log = [];

    public function __construct(public readonly int $id = 1)
    {
    }
}
