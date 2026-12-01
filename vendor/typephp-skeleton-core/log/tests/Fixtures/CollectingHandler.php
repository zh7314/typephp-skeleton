<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log\Tests\Fixtures;

use TypePhpSkeleton\Log\AbstractHandler;
use TypePhpSkeleton\Log\Level;
use TypePhpSkeleton\Log\Record;

/** 收集器：把记录留在内存里，供断言（不落盘） */
final class CollectingHandler extends AbstractHandler
{
    /** @var array<int, Record> */
    public array $records = [];

    public function __construct(int $minSeverity = Level::DEBUG)
    {
        parent::__construct($minSeverity, null, 0);
    }

    public function handle(Record $record, array $context = []): void
    {
        $this->records[] = $record;
    }

    protected function write(string $payload): void
    {
    }
}
