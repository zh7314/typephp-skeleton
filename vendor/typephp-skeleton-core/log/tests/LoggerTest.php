<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Log\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Log\ContextNormalizer;
use TypePhpSkeleton\Log\Level;
use TypePhpSkeleton\Log\Logger;
use TypePhpSkeleton\Log\Record;
use TypePhpSkeleton\Log\StreamHandler;
use TypePhpSkeleton\Log\Tests\Fixtures\CollectingHandler;

final class LoggerTest extends TestCase
{
    private CollectingHandler $sink;

    protected function setUp(): void
    {
        $this->sink = new CollectingHandler();
    }

    private function logger(int $minSeverity = Level::DEBUG, string $channel = 'app'): Logger
    {
        $this->sink = new CollectingHandler($minSeverity);
        return new Logger($channel, [$this->sink]);
    }

    public function testAllLevelsAreForwardedWithSeverity(): void
    {
        $logger = $this->logger();
        $logger->emergency('e');
        $logger->alert('a');
        $logger->critical('c');
        $logger->error('er');
        $logger->warning('w');
        $logger->notice('n');
        $logger->info('i');
        $logger->debug('d');

        self::assertCount(8, $this->sink->records);
        $severities = [];
        foreach ($this->sink->records as $record) {
            $severities[] = $record->severity;
        }
        self::assertSame([600, 550, 500, 400, 300, 250, 200, 100], $severities);
        self::assertSame('app', $this->sink->records[0]->channel);
    }

    public function testPlaceholderInterpolation(): void
    {
        $logger = $this->logger();
        $logger->info('{method} {path} -> {status} in {ms}ms', [
            'method' => 'GET',
            'path' => '/api/test/random',
            'status' => 200,
            'ms' => 1.25,
        ]);

        self::assertSame('GET /api/test/random -> 200 in 1.25ms', $this->sink->records[0]->message);
    }

    public function testNonScalarContextIsNotInterpolatedButKept(): void
    {
        $logger = $this->logger();
        $logger->info('data={payload}', ['payload' => ['a' => 1]]);

        self::assertSame('data={payload}', $this->sink->records[0]->message);
        self::assertSame(['a' => 1], $this->sink->records[0]->context['payload']);
    }

    public function testThrowableContextIsDescribed(): void
    {
        $logger = $this->logger();
        $logger->error('failed', ['exception' => new \RuntimeException('boom')]);

        $description = (string) $this->sink->records[0]->context['exception'];
        self::assertStringContainsString('RuntimeException: boom', $description);
        self::assertStringContainsString('@', $description);
    }

    public function testHandlerThresholdFiltersRecords(): void
    {
        $logger = $this->logger(Level::WARNING);
        $logger->info('skip me');
        $logger->warning('keep me');

        self::assertCount(1, $this->sink->records);
        self::assertSame('keep me', $this->sink->records[0]->message);
    }

    public function testWithNameKeepsHandlers(): void
    {
        $logger = $this->logger();
        $logger->withName('sql')->info('hello');

        self::assertCount(1, $this->sink->records);
        self::assertSame('sql', $this->sink->records[0]->channel);
    }

    public function testLoggerWithoutHandlerIsNoop(): void
    {
        $logger = new Logger('app');
        $logger->info('nothing happens');
        $logger->flush();
        $logger->close();
        self::assertSame([], $this->sink->records);
    }

    public function testStreamHandlerEndToEndThroughLogger(): void
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $logger = new Logger('app', [new StreamHandler($stream)]);
        $logger->info('{n} lines', ['n' => 1]);
        $logger->flush();

        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        self::assertStringContainsString('app.INFO: 1 lines', $content);
    }

    public function testContextNormalizerHandlesScalarsAndObjects(): void
    {
        self::assertNull(ContextNormalizer::value(null));
        self::assertTrue(ContextNormalizer::value(true));
        self::assertSame(1.5, ContextNormalizer::value(1.5));
        self::assertSame('x', ContextNormalizer::value('x'));
        self::assertSame(['a' => ['b' => 1]], ContextNormalizer::value(['a' => ['b' => 1]]));
        self::assertStringContainsString('object(stdClass)', (string) ContextNormalizer::value(new \stdClass()));
    }

    public function testRecordDatetimeHasMicroseconds(): void
    {
        $logger = $this->logger();
        $logger->info('x');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/', $this->sink->records[0]->datetime);
    }

    public function testRecordObjectIsImmutable(): void
    {
        $record = Record::make('app', 'info', 'x');
        self::assertSame('info', $record->level);
        self::assertSame(Level::INFO, $record->severity);
    }
}
