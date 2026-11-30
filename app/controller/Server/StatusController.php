<?php

declare(strict_types=1);

namespace App\Controller\Server;

use TypePhpSkeleton\Database\Connection;
use TypePhpSkeleton\Kernel\Request;
use TypePhpSkeleton\Kernel\Response;

/**
 * 服务器级管理示例控制器（对应 phpMyAdmin Server 域）。
 */
final class StatusController
{
    public function status(Request $request): Response
    {
        $pdo = Connection::forServer(\Config\Database::DEFAULT_SERVER);
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $variables = [];
        foreach ($pdo->query('SHOW GLOBAL STATUS WHERE Variable_name IN ("Threads_connected","Uptime","Questions")') as $row) {
            $variables[(string) $row['Variable_name']] = (string) $row['Value'];
        }
        return Response::json([
            'version' => $version,
            'status' => $variables,
        ]);
    }

    public function databases(Request $request): Response
    {
        $pdo = Connection::forServer(\Config\Database::DEFAULT_SERVER);
        $rows = $pdo->query(
            'SELECT SCHEMA_NAME, DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME
             FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME'
        )->fetchAll(\PDO::FETCH_ASSOC);
        return Response::json(['databases' => $rows]);
    }
}
