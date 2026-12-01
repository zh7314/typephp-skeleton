<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Log\JsonFormatter;
use TypePhpSkeleton\Log\LineFormatter;
use TypePhpSkeleton\Log\Record;

final class FormatterTest extends TestCase
{
    private function record(string $level = 'info', string $message = 'hello'): Record
    {
        return Record::make('app', $level, $message, [], '2026-12-01T10:20:30.000000+08:00');
    }

    public function testLineFormat(): void
    {
        $line = (new LineFormatter())->format($this->record(), ['id' => 7]);

        self::assertStringContainsString('[2026-12-01 10:20:30] app.INFO: hello', $line);
        self::assertStringContainsString('{"id":7}', $line);
        self::assertStringEndsWith("\n", $line);
    }

    public function testLineFormatFlattensNewlinesToKeepOneRecordPerLine(): void
    {
        $line = (new LineFormatter())->format($this->record('error', "line1\nline2\r\nline3"));

        self::assertSame(1, substr_count($line, "\n"));
        self::assertStringContainsString('line1\nline2\nline3', $line);
    }

    public function testLineFormatWithoutContext(): void
    {
        $line = (new LineFormatter())->format($this->record());
        self::assertSame("[2026-12-01 10:20:30] app.INFO: hello\n", $line);
    }

    public function testJsonFormatIsValidJson(): void
    {
        $line = (new JsonFormatter())->format($this->record('warning'), ['user' => 'root']);
        $decoded = json_decode(trim($line), true);

        self::assertIsArray($decoded);
        self::assertSame('app', $decoded['channel']);
        self::assertSame('warning', $decoded['level']);
        self::assertSame(300, $decoded['severity']);
        self::assertSame('root', $decoded['user']);
        self::assertSame(1, substr_count($line, "\n"));
    }

    public function testRecordDefaultsUnknownLevelToInfo(): void
    {
        $record = Record::make('app', 'no-such-level', 'x');
        self::assertSame('info', $record->level);
        self::assertSame(200, $record->severity);
    }
}
