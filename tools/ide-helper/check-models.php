<?php

declare(strict_types=1);

/**
 * T1 IDE Helper（第二阶段）：模型属性 ↔ 表结构一致性校验。
 *
 * 解决什么问题：`App\Model\*` 的属性是手写声明，`Model::toRow()/fill()` 只认这些属性——
 * 表里有一列但模型漏声明，那一列就永远读不到也写不进（静默丢数据）；反过来，
 * 模型多声明一个不存在的列，SQL 直接 `Unknown column` 报错。这两类错误都不会在单测里自然暴露，
 * 只会在某天「保存成功但字段没变」时被发现。
 *
 * 除此之外还比三件事：类型族是否兼容（int ↔ varchar 这类错配）、可空性是否与列一致、
 * 列宽/无默认值的必填列是否在模型里给了可用的默认值。
 *
 * 用法：
 *   php tools/ide-helper/check-models.php              # 校验，有 ERROR 非零退出（门禁用）
 *   php tools/ide-helper/check-models.php --server=2   # 校验第二台库（双库矩阵）
 *   php tools/ide-helper/check-models.php --verbose    # 连 WARN 也逐条列出（默认也列，--quiet 只列 ERROR）
 *
 * 需要连 MySQL（information_schema），所以门禁里跟 phpunit 一样在容器内跑。
 *
 * 边界：只做「结构契约」，不判断业务语义（`is_show=10` 是显示还是隐藏，脚本不关心）。
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

use TypePhpSkeleton\Database\ConnectionFactory;
use TypePhpSkeleton\Orm\Model;
use TypePhpSkeleton\Schema\SchemaReader;

/**
 * 默认库走 Registry 键（不是 `Config\Database::DEFAULT_SERVER` 常量）：
 * 常量是编译期值，读不到 `TYPEPHP_SKELETON_DATABASE_DEFAULT_SERVER`——
 * 双库矩阵靠 env 切库，读常量会让「@ mysql57」那一遍实际还连 8.0。
 */
$serverId = (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1);
$quiet = false;
$json = false;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--server=')) {
        $serverId = (int) substr($arg, strlen('--server='));
    } elseif ($arg === '--quiet') {
        $quiet = true;
    } elseif ($arg === '--json') {
        $json = true;
    }
}

/**
 * PHP 属性类型 → 可接受的 MySQL 类型族。
 *
 * 故意放宽：`string` 接受日期/时间/枚举/小数（CMS 里日期就是字符串），
 * 宁可漏报也不要每天报一堆假警——类型族错了（int 对 varchar）才是真问题。
 *
 * @return list<string>
 */
function allowed_sql_types(string $phpType): array
{
    return match ($phpType) {
        'int' => ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'year', 'bit'],
        'float' => ['float', 'double', 'decimal', 'numeric'],
        'string' => [
            'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext',
            'enum', 'set', 'date', 'datetime', 'timestamp', 'time', 'year',
            'json', 'decimal', 'numeric', 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob',
        ],
        'bool' => ['tinyint', 'bit'],
        'array' => ['json', 'text', 'mediumtext', 'longtext'],
        default => [],
    };
}

/** 剥掉长度/unsigned/zerofill，只留类型名：`bigint(20) unsigned` → `bigint` */
function sql_type_family(string $columnType): string
{
    $type = strtolower(trim($columnType));
    $type = preg_replace('/\(.*/', '', $type) ?? $type;
    $type = preg_replace('/\s+(unsigned|zerofill)\b.*/', '', $type) ?? $type;

    return trim($type);
}

/** 扫 app/Model 下的模型类名（按 PSR-4 反推，不 require，交给 autoload） */
function model_classes(string $root): array
{
    $classes = [];
    $base = $root . '/app/Model';
    // 纯骨架不带任何模型，目录可能不存在：0 个模型是合法状态，不当错误
    if (!is_dir($base)) {
        return $classes;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($base) + 1, -4);
        $classes[] = 'App\\Model\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
    }
    sort($classes);

    return $classes;
}

$reader = new SchemaReader(ConnectionFactory::make($serverId));
/** 把实际连到的服务器版本打出来：双库矩阵时「@ mysql57」是否真的连到 5.7 一眼可见 */
$serverRaw = $reader->version()->raw;
$report = [];
$errorCount = 0;
$warnCount = 0;
$modelCount = 0;
$columnCount = 0;

foreach (model_classes($root) as $class) {
    $ref = new ReflectionClass($class);
    if ($ref->isAbstract() || !$ref->isSubclassOf(Model::class)) {
        continue;
    }

    $qualified = $class::qualifiedTable();
    if (!str_contains($qualified, '.')) {
        $report[] = ['model' => $class, 'table' => $qualified, 'level' => 'ERROR', 'message' => '无法确定库名（database.default_database 为空）'];
        $errorCount++;
        continue;
    }

    [$database, $table] = explode('.', $qualified, 2);
    $columns = $reader->listColumns($database, $table);
    if ($columns === []) {
        $report[] = ['model' => $class, 'table' => $qualified, 'level' => 'ERROR', 'message' => '表不存在或没有列'];
        $errorCount++;
        continue;
    }

    $byName = [];
    foreach ($columns as $column) {
        $byName[$column['name']] = $column;
    }
    $modelCount++;
    $columnCount += count($columns);

    /** 只收「本类自己声明的实例属性」，基类的 relations 等不算列 */
    $props = [];
    foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC) as $prop) {
        if ($prop->isStatic() || $prop->getDeclaringClass()->getName() !== $class) {
            continue;
        }
        $props[$prop->getName()] = $prop;
    }

    unset($prop);

    foreach (array_diff(array_keys($byName), array_keys($props)) as $missing) {
        $report[] = ['model' => $class, 'table' => $qualified, 'level' => 'ERROR', 'message' => '表有列、模型缺属性：' . $missing . '（该列读写都会被丢弃）'];
        $errorCount++;
    }
    foreach (array_diff(array_keys($props), array_keys($byName)) as $extra) {
        $report[] = ['model' => $class, 'table' => $qualified, 'level' => 'ERROR', 'message' => '模型有属性、表无此列：' . $extra . '（SQL 会 Unknown column）'];
        $errorCount++;
    }

    foreach ($props as $name => $prop) {
        if (!isset($byName[$name])) {
            continue;
        }
        $column = $byName[$name];
        $family = sql_type_family($column['type']);
        $type = $prop->getType();
        $phpType = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($phpType === null) {
            $report[] = ['model' => $class, 'table' => $qualified, 'level' => 'WARN', 'message' => $name . ' 没有类型声明（列 ' . $column['type'] . '）'];
            $warnCount++;
            continue;
        }

        $allowed = allowed_sql_types($phpType);
        if ($allowed !== [] && !in_array($family, $allowed, true)) {
            $report[] = ['model' => $class, 'table' => $qualified, 'level' => 'ERROR', 'message' => $name . ' 类型不匹配：PHP ' . $phpType . ' ← SQL ' . $column['type']];
            $errorCount++;
        }

        $allowsNull = $type->allowsNull();
        if ($column['nullable'] && !$allowsNull) {
            $report[] = ['model' => $class, 'table' => $qualified, 'level' => 'WARN', 'message' => $name . ' 列可空但属性不可空（NULL 会被折成默认值 ' . var_export($prop->hasDefaultValue() ? $prop->getDefaultValue() : null, true) . '）'];
            $warnCount++;
        }
        if (!$column['nullable'] && $allowsNull && $column['default'] === null && !str_contains($column['extra'], 'auto_increment')) {
            $report[] = ['model' => $class, 'table' => $qualified, 'level' => 'WARN', 'message' => $name . ' 列 NOT NULL 且无默认值，属性却可空（null 会直接 SQL 报错）'];
            $warnCount++;
        }
    }
}

if ($json) {
    echo json_encode(
        ['servers' => $serverId, 'errors' => $errorCount, 'warnings' => $warnCount, 'items' => $report],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    ) . PHP_EOL;
} else {
    echo '模型检查（server=' . $serverId . ' / ' . $serverRaw . '）：' . $modelCount . ' 个模型 / ' . $columnCount . ' 列，差异 ' . count($report) . ' 条' . PHP_EOL;
    foreach ($report as $item) {
        if ($quiet && $item['level'] !== 'ERROR') {
            continue;
        }
        echo '  [' . $item['level'] . '] ' . $item['model'] . ' @ ' . $item['table'] . ' — ' . $item['message'] . PHP_EOL;
    }
    echo 'ERROR ' . $errorCount . ' / WARN ' . $warnCount . PHP_EOL;
}

exit($errorCount > 0 ? 1 : 0);
