<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Orm\Query;

/**
 * 编译结果：一段 SQL 加它的顺序绑定值。
 *
 * 存在的意义是让「SQL 长什么样」和「绑定值是什么」能一起被断言，
 * 单测直接拿它做快照，执行时再原样喂给 `DB::select()/execute()`。
 */
final class Compiled
{
    /** @var list<mixed> */
    public array $bindings;

    /**
     * @param list<mixed> $bindings
     */
    public function __construct(public string $sql, array $bindings)
    {
        $this->bindings = $bindings;
    }
}
