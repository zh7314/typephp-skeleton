<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Tests\Relations;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Database\DB;
use TypePhpSkeleton\Database\QueryLogger;
use TypePhpSkeleton\Database\Tests\Fixtures\RecordingLogger;
use TypePhpSkeleton\Orm\Tests\Fixtures\RelGroup;
use TypePhpSkeleton\Orm\Tests\Fixtures\RelUser;

/**
 * 关联集成测试：需要可连通的 mysql80，否则跳过。
 *
 * **核心断言是「查询条数」**：关联最容易写出的 bug 不是结果错，而是 N+1——
 * 结果全对，只是父记录有多少条就发多少次查询。所以这里用 QueryLogger 的
 * 「记录全部 SQL」模式把每条查询都收下来数一数，预加载前后条数必须**不随父记录数增长**。
 *
 * 计数一律用 `countQueries()` 前后相减，而不是清空 records：
 * 「取父记录」本身也是一条查询，手动 reset 很容易漏掉一半用例（本轮就漏过）。
 */
final class RelationsTest extends TestCase
{
    private RecordingLogger $recorder;

    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \Config\Database::DEFAULT_SERVER);
            $pdo->query('SELECT 1');
            unset($pdo);
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }

        $this->createTables();
        $this->seed();

        $this->recorder = new RecordingLogger();
        // 阈值 0 + 记录全部：每条 SQL 都会进 records，用来数查询条数
        DB::setQueryLogger(new QueryLogger($this->recorder, 0, true));
    }

    protected function tearDown(): void
    {
        DB::setQueryLogger(null);
    }

    public function testBelongsToLazy(): void
    {
        $user = RelUser::findOrFail(1);

        $group = null;
        $queries = $this->countQueries(function () use ($user, &$group): void {
            $group = $user->group()->getResults();
        });

        self::assertInstanceOf(RelGroup::class, $group);
        self::assertSame('g1', $group->name);
        self::assertSame(1, $queries, '懒加载 belongsTo 应只发 1 条查询');
    }

    public function testHasManyLazy(): void
    {
        $group = RelGroup::findOrFail(1);

        $users = [];
        $queries = $this->countQueries(function () use ($group, &$users): void {
            $users = $group->users()->getResults();
        });

        self::assertCount(2, $users);
        self::assertSame('u1', $users[0]->name);
        self::assertSame(1, $queries);
    }

    public function testHasOneLazy(): void
    {
        $group = RelGroup::findOrFail(1);

        $user = null;
        $queries = $this->countQueries(function () use ($group, &$user): void {
            $user = $group->firstUser()->getResults();
        });

        self::assertNotNull($user);
        self::assertSame(1, $user->group_id);
        self::assertSame(1, $queries);
    }

    public function testBelongsToManyLazyUsesTwoQueries(): void
    {
        $user = RelUser::findOrFail(1);

        $roles = [];
        $queries = $this->countQueries(function () use ($user, &$roles): void {
            $roles = $user->roles()->getResults();
        });

        self::assertCount(2, $roles);
        self::assertSame('r10', $roles[0]->name);
        self::assertSame(2, $queries, '多对多懒加载 = 中间表 1 条 + 关联表 1 条');
    }

    public function testBelongsToEagerLoadIsNotNPlusOne(): void
    {
        $users = RelUser::all();
        self::assertCount(3, $users);

        // 父记录 3 条，预加载后仍然只发 1 条查询
        $queries = $this->countQueries(function () use ($users): void {
            $users[0]->group()->eagerLoad($users);
        });

        self::assertSame(1, $queries, 'N+1 说明预加载没生效');
        self::assertSame('g1', $users[0]->relation('group')->name);
        self::assertSame('g1', $users[1]->relation('group')->name);
        self::assertNull($users[2]->relation('group'), 'group_id 指向不存在的组时应为 null');
    }

    public function testHasManyEagerLoadIsNotNPlusOne(): void
    {
        $groups = RelGroup::all();
        self::assertCount(2, $groups);

        $queries = $this->countQueries(function () use ($groups): void {
            $groups[0]->users()->eagerLoad($groups);
        });

        self::assertSame(1, $queries);
        self::assertCount(2, $groups[0]->relation('users'));
        self::assertCount(0, $groups[1]->relation('users'));
    }

    public function testBelongsToManyEagerLoadIsNotNPlusOne(): void
    {
        $users = RelUser::all();
        self::assertCount(3, $users);

        $queries = $this->countQueries(function () use ($users): void {
            $users[0]->roles()->eagerLoad($users);
        });

        self::assertSame(2, $queries, '预加载多对多固定 2 条，不随父记录数增长');
        self::assertCount(2, $users[0]->relation('roles'));
        self::assertCount(1, $users[1]->relation('roles'));
        self::assertCount(0, $users[2]->relation('roles'));
    }

    public function testRelationStorageIsNotAColumn(): void
    {
        $user = RelUser::findOrFail(1);
        $user->group()->eagerLoad([$user]);

        self::assertTrue($user->hasRelation('group'));
        self::assertArrayNotHasKey('relations', $user->toRow(), '关联缓存不能混进列集合');
        self::assertArrayNotHasKey('group', $user->toRow(), '关联也不能被当成动态属性写进行数据');
    }

    /**
     * 只统计 $work 期间新产生的查询条数。
     */
    private function countQueries(callable $work): int
    {
        $before = count($this->recorder->records);
        $work();

        return count($this->recorder->records) - $before;
    }

    private function createTables(): void
    {
        $statements = [
            'CREATE TABLE IF NOT EXISTS typephp_test.tpc_rel_group ('
            . ' id INT UNSIGNED NOT NULL, name VARCHAR(32) NOT NULL DEFAULT \'\', PRIMARY KEY (id)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            'CREATE TABLE IF NOT EXISTS typephp_test.tpc_rel_user ('
            . ' id INT UNSIGNED NOT NULL, group_id INT UNSIGNED NOT NULL DEFAULT 0,'
            . ' name VARCHAR(32) NOT NULL DEFAULT \'\', PRIMARY KEY (id), KEY idx_group (group_id)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            'CREATE TABLE IF NOT EXISTS typephp_test.tpc_rel_role ('
            . ' id INT UNSIGNED NOT NULL, name VARCHAR(32) NOT NULL DEFAULT \'\', PRIMARY KEY (id)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            'CREATE TABLE IF NOT EXISTS typephp_test.tpc_rel_user_role ('
            . ' user_id INT UNSIGNED NOT NULL, role_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, role_id)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
        ];
        foreach ($statements as $sql) {
            DB::execute($sql);
        }
    }

    private function seed(): void
    {
        DB::execute('DELETE FROM typephp_test.tpc_rel_user_role');
        DB::execute('DELETE FROM typephp_test.tpc_rel_user');
        DB::execute('DELETE FROM typephp_test.tpc_rel_role');
        DB::execute('DELETE FROM typephp_test.tpc_rel_group');

        DB::execute("INSERT INTO typephp_test.tpc_rel_group (id, name) VALUES (1, 'g1'), (2, 'g2')");
        DB::execute(
            "INSERT INTO typephp_test.tpc_rel_user (id, group_id, name) VALUES"
            . " (1, 1, 'u1'), (2, 1, 'u2'), (3, 99, 'u3')"
        );
        DB::execute("INSERT INTO typephp_test.tpc_rel_role (id, name) VALUES (10, 'r10'), (11, 'r11')");
        DB::execute('INSERT INTO typephp_test.tpc_rel_user_role (user_id, role_id) VALUES (1, 10), (1, 11), (2, 10)');
    }
}
