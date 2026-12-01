<?php

declare(strict_types=1);

namespace App\Controller\Server;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Database\DB;
use TypePhpSkeleton\Schema\SchemaReader;
use TypePhpSkeleton\Schema\ServerVersion;

/**
 * 服务器级管理示例控制器（对应 phpMyAdmin Server 域）。
 *
 * B6 起元数据读取统一走 `TypePhpSkeleton\Schema\SchemaReader`：
 * 版本能力判断、字段裁剪、出参归一化都在 schema 包里，控制器只负责拼响应。
 */
final class StatusController
{
    public function status(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = DB::run(static function (\PDO $pdo): array {
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $variables = [];
            foreach ($pdo->query(
                'SHOW GLOBAL STATUS WHERE Variable_name IN ("Threads_connected","Uptime","Questions")'
            ) as $row) {
                $variables[(string) $row['Variable_name']] = (string) $row['Value'];
            }
            return ['version' => $version, 'status' => $variables];
        }, (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));

        return Response::json($data);
    }

    /**
     * GET /api/server/databases：库列表 + 服务端版本能力（B6）。
     *
     * 返回 `capabilities` 是给排障用的：一眼看出当前连的是 5.7 / 8.0 / 9.x，
     * 以及 SchemaReader 认为它支持哪些 `information_schema` 扩展列。
     */
    public function databases(Request $request): Response
    {
        $serverId = (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1);

        /** @var array<string, mixed> $payload */
        $payload = SchemaReader::withServer($serverId, static function (SchemaReader $reader) use ($serverId): array {
            $version = $reader->version();

            return [
                'server_id' => $serverId,
                'version' => self::describeVersion($version),
                'capabilities' => self::describeCapabilities($version),
                'databases' => $reader->listDatabases(),
            ];
        });

        return Response::json($payload);
    }

    /**
     * GET /api/server/tables?db=typephp_test：表列表（引擎 / 行数估算 / 排序规则 / 注释）。
     */
    public function tables(Request $request): Response
    {
        $database = (string) $request->queryParam(
            'db',
            (string) \TypePhpSkeleton\Config\Repository::get('database.default_database', 'typephp_test')
        );
        $serverId = (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1);

        /** @var array<string, mixed> $payload */
        $payload = SchemaReader::withServer(
            $serverId,
            static function (SchemaReader $reader) use ($database): array {
                return [
                    'database' => $database,
                    'version' => self::describeVersion($reader->version()),
                    'tables' => $reader->listTables($database),
                ];
            }
        );

        return Response::json($payload);
    }

    /**
     * GET /api/server/table/{db}/{table}：单表详情（概要 + 列 + 索引）。
     *
     * 这是 B6 的主验收接口：一次请求把「版本判据 → 字段裁剪 → 归一化 → 聚合」全链路走完。
     * 表不存在返回 404，而不是空数组——空数组会被 UI 当成「表存在但没有列」。
     */
    public function table(Request $request, string $db, string $table): Response
    {
        $serverId = (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1);

        /** @var array<string, mixed>|null $payload */
        $payload = SchemaReader::withServer(
            $serverId,
            static function (SchemaReader $reader) use ($db, $table): ?array {
                $info = $reader->tableInfo($db, $table);
                if ($info === null) {
                    return null;
                }

                return [
                    'database' => $db,
                    'table' => $table,
                    'version' => self::describeVersion($reader->version()),
                    'info' => $info,
                    'columns' => $reader->listColumns($db, $table),
                    'indexes' => $reader->listIndexes($db, $table),
                ];
            }
        );

        if ($payload === null) {
            return Response::error('table not found: ' . $db . '.' . $table, 404);
        }

        return Response::json($payload);
    }

    /**
     * GET /api/server/database/{id}：A9 的路径参数示例接口。
     *
     * 全链验证「路由 `{id:\d+}` → 控制器形参 `int $id` → Repository 取 servers → 响应」。
     * 不返回 password 字段：这是给 UI 选服务器用的，不是凭据接口。
     */
    public function database(Request $request, int $id): Response
    {
        /** @var array<int, array<string, mixed>> $servers */
        $servers = (array) \TypePhpSkeleton\Config\Repository::get('database.servers', []);
        if (!isset($servers[$id])) {
            return Response::error('server not found: ' . $id, 404);
        }

        $server = $servers[$id];
        unset($server['password']);

        return Response::json([
            'id' => $id,
            'id_type' => gettype($id),
            'server' => $server,
            'default' => $id === (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1),
        ]);
    }

    /** @return array<string, bool|string> */
    private static function describeVersion(ServerVersion $version): array
    {
        return [
            'raw' => $version->raw,
            'family' => $version->family(),
            'maria_db' => $version->mariaDb,
        ];
    }

    /** @return array<string, bool> */
    private static function describeCapabilities(ServerVersion $version): array
    {
        return [
            'index_visibility' => $version->supportsIndexVisibility(),
            'functional_index' => $version->supportsFunctionalIndex(),
            'column_srs_id' => $version->supportsColumnSrsId(),
            'check_constraints' => $version->supportsCheckConstraints(),
        ];
    }
}
