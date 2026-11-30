#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * 开发期入口（仅普通 PHP CLI 使用，不参与 tpc 编译）。
 *
 * 用法：
 *   php start.php                      # 打印帮助
 *   php -S 127.0.0.1:8080 start.php    # 用 PHP 内置服务器跑业务（开发推荐）
 *
 * 发布产物由 tpc 编译的 main.php 提供，二者共用同一套 Kernel。
 */
require_once __DIR__ . '/support/Autoload.php';

use Support\App;

Support\Autoload::boot();
App::runDev();
