<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\QueryLogger;
use TypePhpSkeleton\Database\Tests\Fixtures\RecordingLogger;

final class QueryLoggerTest extends TestCase
{
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testFastQueryIsSilentByDefault(): void
    {
        $subject = new QueryLogger($this->logger, 100, false);

        $subject->measure('SELECT 1', [], 3.2);

        self::assertSame([], $this->logger->records, '默认只记慢查询，快查询必须静默');
    }

    public function testSlowQueryLogsWarningWithContext(): void
    {
        $subject = new QueryLogger($this->logger, 50, false);

        $subject->measure("SELECT *\n  FROM admin\n WHERE id = ?", ['id' => 7], 128.456);

        self::assertCount(1, $this->logger->records);
        $record = $this->logger->records[0];
        self::assertSame('warning', $record['level']);
        self::assertSame('SELECT * FROM admin WHERE id = ?', $record['context']['sql'], 'SQL 必须压成一行');
        self::assertSame(128.46, $record['context']['ms']);
        self::assertSame(50, $record['context']['threshold_ms']);
        self::assertSame(['id' => 7], $record['context']['bindings']);
    }

    public function testThresholdBoundaryCountsAsSlow(): void
    {
        $subject = new QueryLogger($this->logger, 100, false);

        $subject->measure('SELECT 1', [], 100.0);

        self::assertCount(1, $this->logger->records, '等于阈值算慢（>=）');
    }

    public function testLogAllEmitsDebugForFastQueries(): void
    {
        $subject = new QueryLogger($this->logger, 100, true);

        $subject->measure('SELECT 2', [], 1.0);

        self::assertCount(1, $this->logger->records);
        self::assertSame('debug', $this->logger->records[0]['level']);
    }

    public function testSensitiveBindingsAreMasked(): void
    {
        $subject = new QueryLogger($this->logger, 0, true);

        $subject->measure('SELECT 1', [
            'user' => 'root',
            'password' => 'super-secret',
            'api_token' => 'abc123',
            'nested' => ['a' => 1],
        ], 1.0);

        $bindings = $this->logger->lastContext()['bindings'];
        self::assertSame('root', $bindings['user']);
        self::assertSame('***', $bindings['password']);
        self::assertSame('***', $bindings['api_token'], 'token 也要打码');
        self::assertSame('array', $bindings['nested'], '非标量只留类型，避免日志爆量');
    }

    public function testLongSqlIsTruncated(): void
    {
        $subject = new QueryLogger($this->logger, 0, true, 20);

        $subject->measure('SELECT ' . str_repeat('a', 100), [], 1.0);

        $sql = (string) $this->logger->lastContext()['sql'];
        self::assertSame(21, mb_strlen($sql), '20 字符 + 省略号（按字符截断，避免劈坏多字节）');
        self::assertStringEndsWith('…', $sql);
    }

    public function testNormalizeCollapsesWhitespace(): void
    {
        $subject = new QueryLogger($this->logger);

        self::assertSame('SELECT a, b FROM t', $subject->normalize("  SELECT a,\n\t b   FROM t  "));
    }
}
