<?php

declare(strict_types=1);

namespace App\Wire;

use App\Controller\TestController;
use App\Service\AdminRepository;
use TypePhpSkeleton\Config\Repository;

/**
 * 装配清单：`php tools/wire/generate.php` 读这些静态方法，生成 `App\Generated\Wire`。
 *
 * 约定（与 google/wire 的 provider 一致）：
 * - 一个方法 = 一种类型，参数就是它依赖的类型，返回类型就是它提供的类型；
 * - 参数只写「必须有」的类依赖；标量配置（端口号、超时）在方法体里自己读 `Repository::get()`；
 * - 只声明会被用到的东西：生成器从路由表的控制器出发做闭包，没被用到的 provider 不会进生成代码。
 *
 * 这些方法只在装配期各跑一次（每个 worker 启动时），不要在方法体里做 IO。
 */
final class Providers
{
    public static function adminRepository(): AdminRepository
    {
        return new AdminRepository((int) Repository::get('database.default_server', 1));
    }

    public static function testController(AdminRepository $adminRepository): TestController
    {
        return new TestController($adminRepository);
    }
}
