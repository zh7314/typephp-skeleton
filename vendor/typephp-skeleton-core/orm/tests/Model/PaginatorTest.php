<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Model;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Orm\Paginator;
use TypePhpSkeleton\Orm\Tests\Fixtures\AdminModel;

/**
 * 分页值对象测试：不连库，只锁页码算术与出参形状。
 */
final class PaginatorTest extends TestCase
{
    public function testPagesRoundUp(): void
    {
        self::assertSame(2, (new Paginator(1, 15, 16, []))->pages);
        self::assertSame(2, (new Paginator(1, 15, 30, []))->pages);
        self::assertSame(3, (new Paginator(1, 10, 21, []))->pages);
        self::assertSame(1, (new Paginator(1, 10, 10, []))->pages);
    }

    public function testEmptyResultHasZeroPages(): void
    {
        $paginator = new Paginator(1, 15, 0, []);

        self::assertSame(0, $paginator->pages);
        self::assertSame([], $paginator->toArray()['items']);
    }

    public function testToArrayMapsModelsToRows(): void
    {
        $model = AdminModel::fromRow(['id' => 7, 'username' => 'probe', 'role' => 'viewer']);
        $paginator = new Paginator(2, 5, 16, [$model]);

        $array = $paginator->toArray();

        self::assertSame(2, $array['page']);
        self::assertSame(5, $array['pageSize']);
        self::assertSame(16, $array['total']);
        self::assertSame(4, $array['pages']);
        self::assertSame('probe', $array['items'][0]['username']);
        self::assertIsArray($array['items'][0]);
    }

    public function testRejectsInvalidPage(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Paginator(0, 15, 0, []);
    }

    public function testRejectsInvalidPageSize(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Paginator(1, 0, 0, []);
    }
}
