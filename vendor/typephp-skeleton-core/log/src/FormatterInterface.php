<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log;

/** 格式化器契约：记录 → 一行（含换行符） */
interface FormatterInterface
{
    /** @param array<string, mixed> $context */
    public function format(Record $record, array $context = []): string;
}
