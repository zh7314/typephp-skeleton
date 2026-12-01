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
        }, \Config\Database::DEFAULT_SERVER);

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
        }, \Config\Database::DEFAULT_SERVER);

        return Response::json(['databases' => $rows]);
    }
}
