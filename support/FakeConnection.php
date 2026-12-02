<?php

declare(strict_types=1);

namespace Support;

use TypePhpSkeleton\Contracts\ConnectionInterface;

/**
 * 自检专用连接桩（D 阶段自检，偏差 C 收口）：只记录 send 调用，不碰任何 IO。
 *
 * 为什么不写在 SelfCheck 方法里：函数/方法内部禁止声明类是 TypePHP 红线，
 * 匿名类在 AOT 下也无先例可依；project.yml 的 sources 含 support/，
 * 这个桩会被一并静态编译，刻意保持零依赖零副作用。
 */
final class FakeConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $sent = [];

    public bool $closed = false;

    public function __construct(
        private readonly string $connectionId,
    ) {
    }

    public function id(): string
    {
        return $this->connectionId;
    }

    public function send(string $data): bool
    {
        $this->sent[] = $data;

        return true;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
