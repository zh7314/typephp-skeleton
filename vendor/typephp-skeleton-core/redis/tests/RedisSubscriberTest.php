<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Redis\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Redis\RedisSubscriber;

/**
 * 订阅端的增量解析：半包、粘包、非 message 包都要正确处理。
 */
final class RedisSubscriberTest extends TestCase
{
    private static function message(string $channel, string $payload): string
    {
        return "*3\r\n$7\r\nmessage\r\n$" . strlen($channel) . "\r\n" . $channel
            . "\r\n$" . strlen($payload) . "\r\n" . $payload . "\r\n";
    }

    public function testFeedHandlesCompleteAndSplitReplies(): void
    {
        $subscriber = new RedisSubscriber('127.0.0.1', 6379);
        $received = [];
        $onMessage = static function (string $channel, string $payload) use (&$received): void {
            $received[] = [$channel, $payload];
        };

        // subscribe 确认包（非 message）应被忽略
        $channel = 'sse:relay';
        $subscriber->feed('*3' . "\r\n" . '$9' . "\r\n" . 'subscribe' . "\r\n"
            . '$' . strlen($channel) . "\r\n" . $channel . "\r\n" . ':1' . "\r\n", $onMessage);
        self::assertSame([], $received);

        // 半包：先给一半，不应触发
        $packet = self::message('sse:relay', '{"a":1}');
        $half = intdiv(strlen($packet), 2);
        $subscriber->feed(substr($packet, 0, $half), $onMessage);
        self::assertSame([], $received);

        // 后半包补齐后触发；同时粘一条完整包
        $subscriber->feed(substr($packet, $half) . self::message('sse:relay', 'second'), $onMessage);
        self::assertSame([['sse:relay', '{"a":1}'], ['sse:relay', 'second']], $received);
    }

    public function testFeedKeepsTrailingPartialReplyForNextChunk(): void
    {
        $subscriber = new RedisSubscriber('127.0.0.1', 6379);
        $received = [];
        $onMessage = static function (string $channel, string $payload) use (&$received): void {
            $received[] = $payload;
        };

        $packet = self::message('c', 'one');
        $subscriber->feed($packet . '*3', $onMessage);
        self::assertSame(['one'], $received);

        // 残余 '*3' 不该被当成完整回复
        $subscriber->feed("\r\n$7\r\ntwo-more\r\n", $onMessage);
        self::assertSame(['one'], $received);
    }
}
