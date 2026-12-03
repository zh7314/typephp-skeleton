<?php

declare(strict_types=1);

/**
 * 装配代码生成器（Wire 形态）：`php tools/wire/generate.php [--check]`
 *
 * - 直接跑：把 `app/Wire/Providers.php` + `config/Route.php` 解析成 `app/Generated/Wire.php`；
 * - `--check`：只校验磁盘上的生成代码是否跟得上（门禁用），不写文件。
 *
 * 生成物是**提交进仓库**的（与 google/wire 的 wire_gen.go 一致）：线上不需要跑生成器，
 * AOT 编译器也只认生成后的那份代码。
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Tools\Wire\WireGenerator;

$root = dirname(__DIR__, 2);
$generator = new WireGenerator(
    providersClass: \App\Wire\Providers::class,
    routeConfigClass: \Config\Route::class,
    outputFile: $root . '/app/Generated/Wire.php',
);

$check = in_array('--check', $argv, true);

try {
    if ($check) {
        if (!$generator->isUpToDate()) {
            fwrite(STDERR, "生成代码已过期：跑 php tools/wire/generate.php 并把 app/Generated/Wire.php 一起提交\n");
            exit(1);
        }
        echo "wire: app/Generated/Wire.php 与 Providers/路由一致\n";
        exit(0);
    }

    $generator->write();
    echo "wire: 已生成 app/Generated/Wire.php\n";
} catch (\RuntimeException $e) {
    fwrite(STDERR, "wire: " . $e->getMessage() . "\n");
    exit(1);
}
