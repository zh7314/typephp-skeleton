<?php

declare(strict_types=1);

/**
 * PSR-12 + declare(strict_types=1) 基线（见 docs/开发与组件规范.md 第七节 G1）。
 *
 * 扫描范围：app / config / support / tests / 第一方组件包源码。
 * 不扫 dist（编译产物）与 vendor 第三方依赖。
 */
$finder = PhpCsFixer\Finder::create()
    ->in([
        __DIR__ . '/app',
        __DIR__ . '/config',
        __DIR__ . '/support',
        __DIR__ . '/tests',
        __DIR__ . '/vendor/typephp-skeleton-core',
    ])
    ->exclude(['dist', 'build'])
    ->name('*.php')
    ->ignoreDotFiles(true)
    ->ignoreVCS(true);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12' => true,
        'declare_strict_types' => true,
    ])
    ->setFinder($finder);
