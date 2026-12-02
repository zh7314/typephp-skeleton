<?php

declare(strict_types=1);

/**
 * T1 IDE Helper（第一阶段）：配置键闭环。
 *
 * 解决什么问题：`Config\Repository::get('server.lisen_port')` 这种拼错的键**不会报错**，
 * 而是静默返回默认值——线上表现是「配置改了没生效」，最难查的一类 bug。
 * 配置类的常量（`Config\Server::LISTEN_PORT`）IDE 本来就能补全，真正的盲区是字符串键。
 *
 * 做两件事：
 *   1. 校验：扫描全仓 `Repository::get('<key>')` 的字面量键，必须都在 `config/src/Registry.php` 注册过；
 *      未注册的键非零退出（可以接进门禁）。
 *   2. 生成：把已注册键写进 `.phpstorm.meta.php`，让 IDE 在 `Repository::get()` 的第一个参数上补全。
 *
 * 用法：
 *   php tools/ide-helper/generate.php           # 校验 + 重新生成 .phpstorm.meta.php
 *   php tools/ide-helper/generate.php --check   # 只校验，不写文件（门禁用）
 *
 * 不做的事（T1 第二阶段）：模型属性 ↔ 表结构一致性校验，需要连 MySQL 读 information_schema，
 * 且 app/Model 的属性目前是手写声明（不是动态列），等 Z 阶段模型稳定后再做。
 */

$root = dirname(__DIR__, 2);
$checkOnly = in_array('--check', $argv ?? [], true);

/** 只扫这些目录：源码 + 框架包；tests 与第三方 vendor 不参与（测试里可以故意写坏键） */
$scanDirs = [
    $root . '/config',
    $root . '/app',
    $root . '/support',
    $root . '/vendor/typephp-skeleton-core',
];

/** @return list<string> */
function phpFiles(array $dirs): array
{
    $files = [];
    foreach ($dirs as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if (str_contains($path, DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $files[] = $path;
        }
    }
    sort($files);

    return $files;
}

/** 从 Registry.php 里抽已注册的键（形如 `'server.listen_port' => static fn ...`） @return list<string> */
function registryKeys(string $registryFile): array
{
    $source = (string) file_get_contents($registryFile);
    preg_match_all("/'([a-z][a-z0-9_]*\.[a-z0-9_.]*)'\s*=>/", $source, $matches);
    $keys = array_values(array_unique($matches[1]));
    sort($keys);

    return $keys;
}

/**
 * 扫使用点，只认「字面量且带点」的键：拼接键（'server.' . $x）的片段不含点，天然排除。
 *
 * @return array<string, list<string>> key => 出现的相对路径列表
 */
function usages(array $files, string $root): array
{
    $usages = [];
    foreach ($files as $file) {
        $source = (string) file_get_contents($file);
        preg_match_all("/Repository::get\(\s*'([a-z][a-z0-9_]*\.[a-z0-9_.]*)'/", $source, $matches);
        foreach (array_unique($matches[1]) as $key) {
            $usages[$key][] = str_replace('\\', '/', substr($file, strlen($root) + 1));
        }
    }
    ksort($usages);

    return $usages;
}

$registryFile = $root . '/vendor/typephp-skeleton-core/config/src/Registry.php';
if (!is_file($registryFile)) {
    echo "[FAIL] 找不到配置注册表：$registryFile\n";
    exit(1);
}

$registered = registryKeys($registryFile);
if ($registered === []) {
    echo "[FAIL] Registry.php 里没抽到任何配置键（正则或文件结构变了？）\n";
    exit(1);
}

$usages = usages(phpFiles($scanDirs), $root);
$unknown = array_diff_key($usages, array_flip($registered));

echo '配置键：注册 ' . count($registered) . ' 个，源码使用 ' . count($usages) . " 个不同键\n";

if ($unknown !== []) {
    echo "\n[FAIL] 以下配置键未在 Registry.php 注册（拼错会静默走默认值）：\n";
    foreach ($unknown as $key => $files) {
        echo '  - ' . $key . "\n";
        foreach (array_slice($files, 0, 3) as $file) {
            echo '      ' . $file . "\n";
        }
    }
    exit(1);
}

echo "[PASS] 所有使用的配置键都已注册\n";

if ($checkOnly) {
    exit(0);
}

$metaFile = $root . '/.phpstorm.meta.php';
$arguments = implode(",\n        ", array_map(static fn (string $key): string => "'" . $key . "'", $registered));
$meta = <<<PHP
<?php

/**
 * 由 tools/ide-helper/generate.php 生成，请勿手改。
 * 作用：让 IDE 在 Config\Repository::get() 的第一个参数上补全已注册的配置键。
 */
namespace PHPSTORM_META {

    expectedArguments(
        \\TypePhpSkeleton\\Config\\Repository::get(),
        0,
        $arguments
    );
}

PHP;

file_put_contents($metaFile, $meta);
echo '[PASS] 已生成 .phpstorm.meta.php（' . count($registered) . " 个键）\n";
