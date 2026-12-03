<?php

declare(strict_types=1);

namespace Tests;

use App\Service\Cms\PermissionService;
use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Database\ConnectionFactory;

/**
 * 接口级权限（Z9）：纯逻辑 + 真实种子数据两条腿。
 *
 * 纯逻辑测「路径映射」，因为它是手写表，最容易写错前缀；
 * 真实数据测「解密 → 组 → 权限」这条链，因为它依赖两张表的逗号串格式，
 * 纯 mock 会把这个坑盖住。
 */
final class PermissionServiceTest extends TestCase
{
    private static ?\PDO $pdo = null;

    protected function setUp(): void
    {
        try {
            $pdo = ConnectionFactory::make((int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));
            $ok = $pdo->query("SHOW TABLES FROM typephp_cms LIKE 'admin_permission'")->fetchColumn() !== false;
            self::$pdo = $ok ? $pdo : null;
        } catch (\PDOException $e) {
            self::markTestSkipped('mysql 不可达：' . $e->getMessage());
        }
        if (self::$pdo === null) {
            self::markTestSkipped('typephp_cms 未初始化');
        }
    }

    /** @return array<string, mixed>|null */
    private function admin(int $id): ?array
    {
        /** @var \PDO $pdo */
        $pdo = self::$pdo;
        $stmt = $pdo->prepare('SELECT * FROM typephp_cms.admin WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function testSuperAdminBypassesEverything(): void
    {
        foreach (['/api/admin/admin/getList', '/api/admin/news/delete', '/nonsense'] as $path) {
            self::assertNull(PermissionService::check(['is_admin' => 10, 'admin_group_ids' => ''], $path));
        }
    }

    public function testAllowUrlPassesWithoutAnyGroup(): void
    {
        // 没分配权限组的普通管理员，仍然能用登录态公共接口
        $admin = ['is_admin' => 99, 'admin_group_ids' => ''];
        self::assertNull(PermissionService::check($admin, '/api/admin/getMenu'));
        self::assertNull(PermissionService::check($admin, '/api/admin/uploadPic'));
        self::assertNull(PermissionService::check($admin, '/api/admin/monitor/overview'));
    }

    public function testNoGroupIsDeniedWithReadableMessage(): void
    {
        $msg = PermissionService::check(['is_admin' => 99, 'admin_group_ids' => ''], '/api/admin/news/getList');
        self::assertNotNull($msg);
        self::assertStringContainsString('权限组', (string) $msg);
    }

    public function testModuleMappingPicksLongestPrefix(): void
    {
        self::assertSame('/website/news/index', PermissionService::matchApi('/api/admin/news/getList'));
        self::assertSame('/website/newsCate/index', PermissionService::matchApi('/api/admin/newsCate/getTree'));
        // `adminLog` 不能被 `admin` 吞掉，否则「看日志」要「管理员」权限
        self::assertSame('/system/log/index', PermissionService::matchApi('/api/admin/adminLog/getList'));
        self::assertSame('/system/group/index', PermissionService::matchApi('/api/admin/adminGroup/getList'));
        self::assertSame('/system/admin/index', PermissionService::matchApi('/api/admin/admin/save'));
        self::assertSame('/system/monitor/index', PermissionService::matchApi('/api/admin/monitor/slowList'));
        // 未知模块不映射，交给后面的「直接命中」判断
        self::assertNull(PermissionService::matchApi('/api/admin/unknown/getList'));
    }

    public function testNormalizeStripsTrailingSlash(): void
    {
        self::assertSame('/api/admin/news/getList', PermissionService::normalize('/api/admin/news/getList/'));
        self::assertSame('/api/admin/news/getList', PermissionService::normalize('  /api/admin/news/getList  '));
        self::assertSame('/', PermissionService::normalize('/'));
    }

    public function testSplitIdsToleratesJsonishAndJunk(): void
    {
        self::assertSame([1, 2, 3], PermissionService::splitIds('1,2,3'));
        self::assertSame([2, 5], PermissionService::splitIds('2, 5, ,abc,0'));
        self::assertSame([3], PermissionService::splitIds('[3]'));
    }

    public function testSeedSuperAdminIsAllowedOnEverything(): void
    {
        $admin = $this->admin(5);
        if ($admin === null) {
            self::markTestSkipped('种子 admin(id=5) 不存在');
        }
        self::assertSame(10, (int) $admin['is_admin']);

        foreach (['/api/admin/news/getList', '/api/admin/adminGroup/save', '/api/admin/adminLog/getList'] as $path) {
            self::assertNull(PermissionService::check($admin, $path));
        }
    }

    public function testSeedNormalAdminIsLimitedToItsGroups(): void
    {
        $admin = $this->admin(1); // zhangwei，组 2：website 全量，无系统管理
        if ($admin === null) {
            self::markTestSkipped('种子 zhangwei(id=1) 不存在');
        }
        self::assertSame(99, (int) $admin['is_admin']);

        self::assertNull(PermissionService::check($admin, '/api/admin/news/getList'), '新闻在组 2 里');
        self::assertNull(PermissionService::check($admin, '/api/admin/product/save'), '产品在组 2 里');

        self::assertNotNull(PermissionService::check($admin, '/api/admin/admin/getList'), '管理员列表不在组 2');
        self::assertNotNull(PermissionService::check($admin, '/api/admin/adminGroup/save'), '管理组不在组 2');
        self::assertNotNull(PermissionService::check($admin, '/api/admin/monitor/slowList'), '监控接口不在组 2');
        self::assertNotNull(PermissionService::check($admin, '/api/admin/adminLog/getList'), '操作日志不在组 2');
    }

    public function testGroupFiveHasMonitorButNotConfig(): void
    {
        // 组 5 的权限：系统管理里的日志(32)/apiLog(37)/监控(40~44)，没有配置(15)
        $admin = ['is_admin' => 99, 'admin_group_ids' => '5'];
        $ids = PermissionService::permissionIds($admin);
        if (!in_array(40, $ids, true)) {
            self::markTestSkipped('种子组 5 结构已变');
        }

        self::assertNull(PermissionService::check($admin, '/api/admin/monitor/slowList'));
        self::assertNotNull(PermissionService::check($admin, '/api/admin/config/getList'));
        self::assertNotNull(PermissionService::check($admin, '/api/admin/news/getList'), '组 5 没有网站模块');
    }

    public function testInterfaceLevelPermissionShowsUpInPaths(): void
    {
        // 接口级权限（is_menu=20，path 直接是 /api/admin/...）要能被 paths() 带出来，
        // 否则精确匹配那一支永远不会命中
        $paths = PermissionService::paths([41, 42]);
        self::assertContains('/api/admin/monitor/overview', $paths);
        self::assertContains('/api/admin/monitor/tableStatus', $paths);
    }

    /**
     * 进程内缓存必须「按组隔离」：键是组 id 串，不是管理员 id，
     * 否则同一个人换组、或两个人不同组，会互相读串。
     */
    public function testPermissionCacheIsPerGroupAndFlushable(): void
    {
        $groupTwo = ['is_admin' => 99, 'admin_group_ids' => '2'];
        $groupFive = ['is_admin' => 99, 'admin_group_ids' => '5'];

        $two = PermissionService::permissionIds($groupTwo);
        $five = PermissionService::permissionIds($groupFive);
        self::assertNotEquals($two, $five, '不同权限组不能共享缓存');

        self::assertSame($two, PermissionService::permissionIds($groupTwo), '二次读取应命中缓存且结果一致');

        PermissionService::flush();
        self::assertSame($two, PermissionService::permissionIds($groupTwo), 'flush 后重建的结果必须与缓存前一致');
    }
}
