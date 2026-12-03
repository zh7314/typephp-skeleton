<?php

declare(strict_types=1);

namespace App\Service;

use TypePhpSkeleton\Database\DB;

/**
 * `typephp_test.admin` 的只读仓储（骨架示例服务）。
 *
 * 存在的意义：演示「服务由 provider 装配、控制器按构造器注入」这条链路，
 * 顺带把 `DB::run` 的 SQL 从控制器里挪出去——控制器只负责把数据变成响应。
 *
 * 无状态（只读 + 一个构造期常量），所以按进程级单例装配是安全的；
 * **不要**在这里持有 `PDO` / Redis 连接：它们是单条物理连接，跨协程复用会串线。
 */
final class AdminRepository
{
    public function __construct(private readonly int $server)
    {
    }

    /** @return array<string, mixed> 随机一条 admin 记录；表为空时返回空数组 */
    public function random(): array
    {
        return DB::run(static function (\PDO $pdo): array {
            $stmt = $pdo->query(
                'SELECT id, username, display_name, role, created_at FROM typephp_test.admin ORDER BY RAND() LIMIT 1'
            );
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            return $row === false ? [] : $row;
        }, $this->server);
    }
}
