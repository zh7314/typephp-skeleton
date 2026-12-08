<?php

declare(strict_types=1);

namespace Tests;

use App\Socket\ImHandler;
use PHPUnit\Framework\TestCase;

final class ImHandlerTest extends TestCase
{
    public function testDirectConversationIsOrderIndependent(): void
    {
        self::assertSame('dm:a:b', ImHandler::directConversation('a', 'b'));
        self::assertSame('dm:a:b', ImHandler::directConversation('b', 'a'));
        // PHP 8 对两个「数字字符串」按数值比较：10 > 9，所以小 uid 在前
        self::assertSame('dm:9:10', ImHandler::directConversation('10', '9'));
        self::assertSame('dm:9:10', ImHandler::directConversation('9', '10'));
        self::assertSame('', ImHandler::directConversation('', 'b'));
        self::assertSame('', ImHandler::directConversation('a', ''));
    }
}
