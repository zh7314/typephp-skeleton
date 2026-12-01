<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Database;

use PDO;
use TypePhpSkeleton\Config\Repository;

/**
 * 数据库门面：借还连接的唯一入口。
 *
 * 业务代码不要直接拿 PDO 长期持有（协程模型下会占死池槽），统一用
 * `DB::run()` / `DB::transaction()` 包住一次完整操作，出作用域即归还。
 */
final class DB
{
    /**
     * 借一条连接执行 $work，结束后自动归还（异常则丢弃连接）。
     *
     * @param callable(PDO): mixed $work
     */
    public static function run(callable $work, int $serverId = -1): mixed
    {
        $id = self::resolveServer($serverId);
        $pool = ConnectionPool::forServer($id);
        $pdo = $pool->get();
        $healthy = true;
        try {
            return $work($pdo);
        } catch (\Throwable $e) {
            $healthy = false;
            throw $e;
        } finally {
            if ($healthy) {
                $pool->put($pdo);
            } else {
                $pool->discard($pdo);
            }
        }
    }

    /**
     * 事务包装：$work 正常返回则提交，抛异常则回滚并丢弃连接。
     *
     * @param callable(PDO): mixed $work
     */
    public static function transaction(callable $work, int $serverId = -1): mixed
    {
        return self::run(static function (PDO $pdo) use ($work): mixed {
            $pdo->beginTransaction();
            try {
                $result = $work($pdo);
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }, $serverId);
    }

    public static function pool(int $serverId = -1): ConnectionPool
    {
        return ConnectionPool::forServer(self::resolveServer($serverId));
    }

    private static function resolveServer(int $serverId): int
    {
        return $serverId > 0 ? $serverId : (int) Repository::get('database.default_server', 1);
    }
}
