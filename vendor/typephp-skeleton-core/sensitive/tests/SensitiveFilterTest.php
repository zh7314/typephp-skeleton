<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Sensitive\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Sensitive\SensitiveFilter;

final class SensitiveFilterTest extends TestCase
{
    public function testContainsAndReplace(): void
    {
        $filter = new SensitiveFilter(['敏感词', 'badword']);

        self::assertTrue($filter->contains('这里有敏感词'));
        self::assertFalse($filter->contains('干净内容'));
        self::assertSame('这里有***', $filter->replace('这里有敏感词'));
        self::assertSame('this is *******', $filter->replace('this is badword'));
    }

    public function testLongerWordsWin(): void
    {
        $filter = new SensitiveFilter(['bad', 'badword']);

        self::assertSame('*******', $filter->replace('badword'));
        self::assertSame(['badword', 'bad'], $filter->words());
    }

    public function testCustomReplacementAndEmptyInput(): void
    {
        $filter = new SensitiveFilter(['x'], '#');

        self::assertSame('##', $filter->replace('xx'));
        self::assertSame('', $filter->replace(''));
        self::assertSame([], (new SensitiveFilter([]))->words());
    }
}
