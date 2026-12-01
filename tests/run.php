<?php

declare(strict_types=1);

/**
 * 骨架自检入口（`php tests/run.php`）。
 *
 * A9 起断言逻辑搬到 `support/SelfCheck.php`，与 `tests/SelfCheckTest.php` 共用同一份；
 * 本文件只负责「不依赖 Composer 的加载 + 打印 PASS/FAIL + 退出码」，
 * 方便在没装 vendor 的机器或容器里快速体检。
 */

use Support\Autoload;
use Support\SelfCheck;

require_once __DIR__ . '/../support/Autoload.php';
Autoload::boot();

$cases = SelfCheck::run();
foreach ($cases as $case) {
    echo ($case['ok'] ? '[PASS] ' : '[FAIL] ') . $case['name']
        . ($case['detail'] !== '' ? '  (' . $case['detail'] . ')' : '')
        . "\n";
}

$failed = SelfCheck::failed($cases);
echo "\n" . count($cases) . ' checks, ' . $failed . " failed\n";

exit($failed === 0 ? 0 : 1);
