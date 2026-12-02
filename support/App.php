<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Kernel\Kernel;

/**
 * 应用引导（webman support\App 的 TypePHP 对应物）。
 *
 * 全部为静态方法，无全局可执行语句，可被 tpc 直接编译。
 */
final class App
{
    public static function runDev(): void
    {
        // PHP 内置服务器（cli-server）下由路由脚本回调；CLI 直跑则打印帮助
        if (php_sapi_name() === 'cli-server') {
            Kernel::handleHttpRequest();
            return;
        }
        self::printUsage();
    }

    public static function printUsage(): void
    {
        echo "TypePhpSkeleton - TypePHP + Swoole AOT framework skeleton\n";
        echo "-----------------------------------------\n";
        echo "dev:      php -S 127.0.0.1:8080 start.php\n";
        echo "compile:  tpc project.yml -O2 -o typephp-skeleton\n";
        echo "run bin:  ./typephp-skeleton\n";
        echo "docker:   docker compose up app mysql80\n";
    }
}
