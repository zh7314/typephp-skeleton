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
    private static ?QueryLogger $queryLogger = null;

    /** 组合根注入（kernel 启动时接上 log 包）；不注入则不计时、不记日志 */
    public static function setQueryLogger(?QueryLogger $queryLogger): void
    {
        self::$queryLogger = $queryLogger;
    }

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

    /**
     * 预编译查询并返回全部行（B2 起带耗时统计）。
     *
     * @param array<string|int, mixed> $bindings
     * @return array<int, array<string, mixed>>
     */
    public static function select(string $sql, array $bindings = [], int $serverId = -1): array
    {
        return self::timed($sql, $bindings, static function (PDO $pdo) use ($sql, $bindings): array {
            $statement = $pdo->prepare($sql);
            $statement->execute($bindings);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        }, $serverId);
    }

    /**
     * 预编译执行写操作，返回受影响行数（B2 起带耗时统计）。
     *
     * @param array<string|int, mixed> $bindings
     */
    public static function execute(string $sql, array $bindings = [], int $serverId = -1): int
    {
        return self::timed($sql, $bindings, static function (PDO $pdo) use ($sql, $bindings): int {
            $statement = $pdo->prepare($sql);
            $statement->execute($bindings);

            return $statement->rowCount();
        }, $serverId);
    }

    /**
     * 预编译插入并返回自增主键（无自增列时返回 0）。
     *
     * 与 `select()`/`execute()` 一样带耗时统计；单独开一个方法是因为
     * `lastInsertId()` 必须在**同一条连接**上取，拿不到 PDO 就没法补。
     *
     * @param array<string|int, mixed> $bindings
     */
    public static function insert(string $sql, array $bindings = [], int $serverId = -1): int
    {
        return self::timed($sql, $bindings, static function (PDO $pdo) use ($sql, $bindings): int {
            $statement = $pdo->prepare($sql);
            $statement->execute($bindings);

            return (int) $pdo->lastInsertId();
        }, $serverId);
    }

    /**
     * @param array<string|int, mixed> $bindings
     * @param callable(PDO): mixed $work
     */
    private static function timed(string $sql, array $bindings, callable $work, int $serverId): mixed
    {
        $start = microtime(true);
        try {
            return self::run($work, $serverId);
        } finally {
            $logger = self::$queryLogger;
            if ($logger !== null) {
                $logger->measure($sql, $bindings, (microtime(true) - $start) * 1000.0);
            }
        }
    }

    private static function resolveServer(int $serverId): int
    {
        return $serverId > 0 ? $serverId : (int) Repository::get('database.default_server', 1);
    }
}
