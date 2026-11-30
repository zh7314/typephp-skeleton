<?php

declare(strict_types=1);

namespace App\Controller;

use TypePhpSkeleton\Database\Connection;
use TypePhpSkeleton\Kernel\Request;
use TypePhpSkeleton\Kernel\Response;

/**
 * 测试 API 控制器（联调冒烟用）：
 *   GET /api/test/random  随机数返回
 *   GET /api/test/admin   admin 表随机取一条
 *   GET /api/test/static  静态文件返回（public/test/demo.html）
 */
final class TestController
{
    public function random(Request $request): Response
    {
        $min = 0;
        $max = 999999;
        return Response::json([
            'random' => random_int($min, $max),
            'min' => $min,
            'max' => $max,
        ]);
    }

    public function admin(Request $request): Response
    {
        $pdo = Connection::forServer(\Config\Database::DEFAULT_SERVER);
        $row = $pdo->query(
            'SELECT id, username, role, created_at FROM typephp_test.admin ORDER BY RAND() LIMIT 1'
        )->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return Response::error('admin 表为空或不存在（检查 mysql80 初始化 SQL 是否已执行）', 404);
        }
        return Response::json(['admin' => $row]);
    }

    public function staticFile(Request $request): Response
    {
        $path = \Config\Server::PUBLIC_PATH . '/test/demo.html';
        return Response::file($path, 'text/html; charset=utf-8');
    }
}
