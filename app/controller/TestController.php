<?php

declare(strict_types=1);

namespace App\Controller;

use TypePhpSkeleton\Contracts\Request;
use TypePhpSkeleton\Contracts\Response;
use TypePhpSkeleton\Database\DB;

/**
 * 骨架自带的三个测试接口，分别覆盖三条最基本链路：
 *
 * - `GET /api/test/random`  纯计算：路由 → 控制器 → JSON
 * - `GET /api/test/admin`   数据链路：连接池 → PDO → typephp_test.admin 随机一条
 * - `GET /api/test/static`  静态文件：public/test/demo.html 直读返回
 *
 * 刻意保持最小：不碰业务表、不写缓存、不产生副作用。要验缓存 / 队列 / 事件，
 * 请在自己的业务项目里加接口，或用对应包的 PHPUnit。
 */
final class TestController
{
    /**
     * 最小 JSON 往返冒烟（不碰 IO）。
     */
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

    /**
     * 数据链路冒烟：协程下走连接池取一条 `typephp_test.admin`。
     *
     * 返回里有中文（`display_name`），乱码即说明 `utf8mb4` 链路断了。
     */
    public function admin(Request $request): Response
    {
        /** @var array<string, mixed> $row */
        $row = DB::run(static function (\PDO $pdo): array {
            $stmt = $pdo->query(
                'SELECT id, username, display_name, role, created_at FROM typephp_test.admin ORDER BY RAND() LIMIT 1'
            );
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            return $row === false ? [] : $row;
        }, (int) \TypePhpSkeleton\Config\Repository::get('database.default_server', 1));

        if ($row === []) {
            return Response::error('admin 表为空或不存在（检查 mysql80 初始化 SQL 是否已执行）', 404);
        }

        return Response::json(['admin' => $row]);
    }

    /**
     * 静态文件冒烟：`public/test/demo.html` → `text/html` 原样返回。
     */
    public function staticFile(Request $request): Response
    {
        $path = (string) \TypePhpSkeleton\Config\Repository::get('server.public_path', 'public') . '/test/demo.html';

        return Response::file($path, 'text/html; charset=utf-8');
    }

    /**
     * 路径参数注入示例（`{id:\d+}` → `int $id`）。
     *
     * **没有注册到路由表**：骨架线上只暴露三个测试接口，这个方法只给
     * `Support\SelfCheck` 用一个独立的 Router 装配后调用，用来覆盖
     * ControllerInvoker 的类型转换。业务项目里把它挂到自己的路由即可。
     */
    public function param(Request $request, int $id): Response
    {
        return Response::json([
            'id' => $id,
            'id_type' => get_debug_type($id),
        ]);
    }
}
