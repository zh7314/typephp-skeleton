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
 * 除主键上界缓存外无状态（只读 + 一个构造期常量），按进程级单例装配是安全的；
 * **不要**在这里持有 `PDO` / Redis 连接：它们是单条物理连接，跨协程复用会串线。
 *
 * 取随机行不用 `ORDER BY RAND()`：那种写法每条请求都要建临时表 + filesort，
 * 16 行的表上实测也贵 40µs 左右（见 docs `Swoole多核与进程模型.md` §十八）。
 * 改成「先取主键上界，再 `id >= random` 取第一条」，走主键索引单次点查。
 * 上界是只读统计量，按 60 秒 TTL 缓存在进程内，不必每条请求都问一次 MySQL。
 */
final class AdminRepository
{
    /** 主键上界缓存有效期（秒） */
    private const MAX_ID_TTL = 60.0;

    private int $maxId = 0;

    private float $maxIdExpiresAt = 0.0;

    /** @var array<int, array<string, mixed>> 整表快照（仅当 TTL > 0 时启用） */
    private array $rows = [];

    private float $rowsExpiresAt = 0.0;

    /** 整表快照 TTL（秒）：0 = 每条请求都回源，保持「真打 DB」的冒烟语义 */
    private readonly float $cacheTtl;

    public function __construct(private readonly int $server)
    {
        $this->cacheTtl = max(0.0, (float) (getenv('TYPEPHP_TEST_ADMIN_CACHE_TTL') ?: 0));
    }

    /** @return array<string, mixed> 随机一条 admin 记录；表为空时返回空数组 */
    public function random(): array
    {
        if ($this->cacheTtl > 0.0) {
            $rows = $this->rows();
            if ($rows !== []) {
                return $rows[array_rand($rows)];
            }
            return [];
        }

        $maxId = $this->maxId();
        if ($maxId <= 0) {
            return [];
        }

        $target = random_int(1, $maxId);

        $row = DB::run(static function (\PDO $pdo) use ($target): array {
            $stmt = $pdo->prepare(
                'SELECT id, username, display_name, role, created_at FROM typephp_test.admin WHERE id >= ? ORDER BY id ASC LIMIT 1'
            );
            $stmt->execute([$target]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            return $row === false ? [] : $row;
        }, $this->server);

        if ($row !== []) {
            return $row;
        }

        // 随机目标落在尾部的 id 空洞里：回绕取最小 id 一条，保证永远有结果
        return DB::run(static function (\PDO $pdo): array {
            $stmt = $pdo->query(
                'SELECT id, username, display_name, role, created_at FROM typephp_test.admin ORDER BY id ASC LIMIT 1'
            );
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            return $row === false ? [] : $row;
        }, $this->server);
    }

    /** 主键上界（进程内缓存 `MAX_ID_TTL` 秒，避免每条请求多一次聚合查询） */
    private function maxId(): int
    {
        $now = microtime(true);
        if ($this->maxId > 0 && $now < $this->maxIdExpiresAt) {
            return $this->maxId;
        }

        $max = DB::run(static function (\PDO $pdo): int {
            $stmt = $pdo->query('SELECT MAX(id) FROM typephp_test.admin');
            $value = $stmt === false ? false : $stmt->fetchColumn();

            return $value === false || $value === null ? 0 : (int) $value;
        }, $this->server);

        $this->maxId = $max;
        $this->maxIdExpiresAt = $now + self::MAX_ID_TTL;

        return $max;
    }

    /**
     * 整表快照（`TYPEPHP_TEST_ADMIN_CACHE_TTL` > 0 时启用）。
     *
     * 为什么可以缓存：这张表是只读的字典类数据，量级只有十几行；
     * 真实业务里权限表、配置表、分类表都是这个形状，一次快照换掉每条请求的一次往返。
     */
    private function rows(): array
    {
        $now = microtime(true);
        if ($this->rows !== [] && $now < $this->rowsExpiresAt) {
            return $this->rows;
        }

        $rows = DB::run(static function (\PDO $pdo): array {
            $stmt = $pdo->query('SELECT id, username, display_name, role, created_at FROM typephp_test.admin ORDER BY id ASC');

            return $stmt === false ? [] : $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }, $this->server);

        $this->rows = $rows;
        $this->rowsExpiresAt = $now + $this->cacheTtl;

        return $rows;
    }
}
