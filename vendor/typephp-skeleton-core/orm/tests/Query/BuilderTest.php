<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Query;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Orm\Query\Builder;

/**
 * 纯编译期测试：不连库，只看「生成的 SQL」和「绑定值顺序」。
 *
 * 绑定值顺序是这个类最容易出错的地方（WHERE 的绑定必须和 `?` 的出现顺序严格一致），
 * 所以每条用例都同时断言 SQL 与 bindings，不单独断言其一。
 */
final class BuilderTest extends TestCase
{
    public function testSelectAll(): void
    {
        $compiled = (new Builder())->table('admin')->compile();

        self::assertSame('SELECT * FROM `admin`', $compiled->sql);
        self::assertSame([], $compiled->bindings);
    }

    public function testSelectColumnsWithAlias(): void
    {
        $compiled = (new Builder())
            ->table('admin')
            ->select(['id', 'username AS name', 'admin.role'])
            ->compile();

        self::assertSame('SELECT `id`, `username` AS `name`, `admin`.`role` FROM `admin`', $compiled->sql);
    }

    public function testTableAlias(): void
    {
        $compiled = (new Builder())->table('admin', 'a')->select(['a.*'])->compile();

        self::assertSame('SELECT `a`.* FROM `admin` AS `a`', $compiled->sql);
    }

    public function testWhereAndOrWhere(): void
    {
        $compiled = (new Builder())
            ->table('admin')
            ->where('role', '=', 'super')
            ->orWhere('role', '=', 'operator')
            ->compile();

        self::assertSame(
            'SELECT * FROM `admin` WHERE `role` = ? OR `role` = ?',
            $compiled->sql
        );
        self::assertSame(['super', 'operator'], $compiled->bindings);
    }

    public function testWhereTwoArgumentsMeansEquals(): void
    {
        $compiled = (new Builder())->table('admin')->where('id', 7)->compile();

        self::assertSame('SELECT * FROM `admin` WHERE `id` = ?', $compiled->sql);
        self::assertSame([7], $compiled->bindings);
    }

    public function testWhereNullAndNotNull(): void
    {
        $compiled = (new Builder())
            ->table('admin')
            ->whereNull('deleted_at')
            ->whereNotNull('last_login_at')
            ->compile();

        self::assertSame(
            'SELECT * FROM `admin` WHERE `deleted_at` IS NULL AND `last_login_at` IS NOT NULL',
            $compiled->sql
        );
        self::assertSame([], $compiled->bindings);
    }

    public function testWhereEqualsNullBecomesIsNull(): void
    {
        $compiled = (new Builder())->table('admin')->where('deleted_at', '=', null)->compile();

        self::assertSame('SELECT * FROM `admin` WHERE `deleted_at` IS NULL', $compiled->sql);
    }

    public function testWhereInAndNotIn(): void
    {
        $compiled = (new Builder())
            ->table('admin')
            ->whereIn('role', ['super', 'operator'])
            ->whereNotIn('id', [1, 2, 3])
            ->compile();

        self::assertSame(
            'SELECT * FROM `admin` WHERE `role` IN (?, ?) AND `id` NOT IN (?, ?, ?)',
            $compiled->sql
        );
        self::assertSame(['super', 'operator', 1, 2, 3], $compiled->bindings);
    }

    public function testEmptyInBecomesConstantCondition(): void
    {
        $compiled = (new Builder())->table('admin')->whereIn('id', [])->compile();
        self::assertSame('SELECT * FROM `admin` WHERE 0 = 1', $compiled->sql);

        $compiled = (new Builder())->table('admin')->whereNotIn('id', [])->compile();
        self::assertSame('SELECT * FROM `admin` WHERE 1 = 1', $compiled->sql);
    }

    public function testBetween(): void
    {
        $compiled = (new Builder())->table('admin')->between('id', 10, 20)->compile();

        self::assertSame('SELECT * FROM `admin` WHERE `id` BETWEEN ? AND ?', $compiled->sql);
        self::assertSame([10, 20], $compiled->bindings);
    }

    public function testJoinIsStructuredColumnsOnly(): void
    {
        $compiled = (new Builder())
            ->table('admin', 'a')
            ->select(['a.id', 'g.name'])
            ->leftJoin('admin_group', 'a.group_id', '=', 'admin_group.id')
            ->compile();

        self::assertSame(
            'SELECT `a`.`id`, `g`.`name` FROM `admin` AS `a`'
            . ' LEFT JOIN `admin_group` ON `a`.`group_id` = `admin_group`.`id`',
            $compiled->sql
        );
    }

    public function testGroupHavingOrderLimitOffset(): void
    {
        $compiled = (new Builder())
            ->table('admin')
            ->select(['role'])
            ->where('id', '>', 0)
            ->groupBy('role')
            ->having('id', '>', 5)
            ->orderBy('role', 'DESC')
            ->limit(10)
            ->offset(20)
            ->compile();

        self::assertSame(
            'SELECT `role` FROM `admin` WHERE `id` > ? GROUP BY `role` HAVING `id` > ?'
            . ' ORDER BY `role` DESC LIMIT 10 OFFSET 20',
            $compiled->sql
        );
        // WHERE 的绑定必须在 HAVING 之前
        self::assertSame([0, 5], $compiled->bindings);
    }

    public function testCountIgnoresOrderAndLimit(): void
    {
        $compiled = (new Builder())
            ->table('admin')
            ->where('role', 'super')
            ->orderBy('id')
            ->limit(5)
            ->compileCount();

        self::assertSame('SELECT COUNT(*) AS `aggregate` FROM `admin` WHERE `role` = ?', $compiled->sql);
        self::assertSame(['super'], $compiled->bindings);
    }

    public function testExistsHasLimitOne(): void
    {
        $compiled = (new Builder())->table('admin')->where('id', 1)->compileExists();

        self::assertSame('SELECT 1 AS `found` FROM `admin` WHERE `id` = ? LIMIT 1', $compiled->sql);
    }

    public function testCompileInsert(): void
    {
        $compiled = (new Builder())->table('admin')->compileInsert([
            'username' => 'probe',
            'role' => 'viewer',
        ]);

        self::assertSame('INSERT INTO `admin` (`username`, `role`) VALUES (?, ?)', $compiled->sql);
        self::assertSame(['probe', 'viewer'], $compiled->bindings);
    }

    public function testCompileUpdatePutsSetBeforeWhere(): void
    {
        $compiled = (new Builder())
            ->table('admin')
            ->where('id', 7)
            ->compileUpdate(['role' => 'auditor']);

        self::assertSame('UPDATE `admin` SET `role` = ? WHERE `id` = ?', $compiled->sql);
        self::assertSame(['auditor', 7], $compiled->bindings);
    }

    public function testCompileDelete(): void
    {
        $compiled = (new Builder())->table('admin')->where('id', 3)->compileDelete();

        self::assertSame('DELETE FROM `admin` WHERE `id` = ?', $compiled->sql);
        self::assertSame([3], $compiled->bindings);
    }

    public function testCompileIncrementAndDecrement(): void
    {
        $compiled = (new Builder())->table('admin')->where('id', 1)->compileIncrement('login_count', 2);
        self::assertSame(
            'UPDATE `admin` SET `login_count` = `login_count` + ? WHERE `id` = ?',
            $compiled->sql
        );
        self::assertSame([2, 1], $compiled->bindings);

        $compiled = (new Builder())->table('admin')->compileIncrement('login_count', 1, true);
        self::assertSame('UPDATE `admin` SET `login_count` = `login_count` - ?', $compiled->sql);
    }

    /**
     * 注入用例：全部必须在**进入数据库之前**就抛 InvalidArgumentException。
     *
     * @param callable(): mixed $operation
     */
    #[DataProvider('injectionProvider')]
    public function testRejectsInjection(callable $operation): void
    {
        $this->expectException(InvalidArgumentException::class);

        $operation();
    }

    /**
     * @return array<string, array{0: callable(): mixed}>
     */
    public static function injectionProvider(): array
    {
        return [
            'table 带分号' => [static fn (): mixed => (new Builder())->table('admin; DROP TABLE admin')],
            'table 带反引号' => [static fn (): mixed => (new Builder())->table('ad`min')],
            'table 带空格' => [static fn (): mixed => (new Builder())->table('admin a')],
            'select 列带括号子查询' => [static fn (): mixed => (new Builder())->table('admin')->select(['id, (SELECT 1)'])],
            'orderBy 方向被篡改' => [static fn (): mixed => (new Builder())->table('admin')->orderBy('id', 'desc; DROP TABLE admin')],
            'where 运算符被篡改' => [static fn (): mixed => (new Builder())->table('admin')->where('id', '= 1 OR 1=1 --', 1)],
            'where 列名带注释' => [static fn (): mixed => (new Builder())->table('admin')->where('id--', '=', 1)],
            'join 右侧不是标识符' => [static fn (): mixed => (new Builder())->table('admin')->join('g', 'a.id', '=', '1=1')],
            'limit 为 0' => [static fn (): mixed => (new Builder())->table('admin')->limit(0)],
            'offset 不带 limit' => [static fn (): mixed => (new Builder())->table('admin')->offset(5)->compile()],
            '未指定表' => [static fn (): mixed => (new Builder())->compile()],
            '空 update' => [static fn (): mixed => (new Builder())->table('admin')->compileUpdate([])],
        ];
    }
}
