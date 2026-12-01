<?php

declare(strict_types=1);

namespace App\Controller\Server;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Database\DB;

/**
 * 服务器级管理示例控制器（对应 phpMyAdmin Server 域）。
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

    public function databases(Request $request): Response
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = DB::run(static function (\PDO $pdo): array {
            return $pdo->query(
                'SELECT SCHEMA_NAME AS schema_name,
                        DEFAULT_CHARACTER_SET_NAME AS charset,
                        DEFAULT_COLLATION_NAME AS collation
                 FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME'
            )->fetchAll(\PDO::FETCH_ASSOC);
        }, (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));

        return Response::json(['databases' => $rows]);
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
}
