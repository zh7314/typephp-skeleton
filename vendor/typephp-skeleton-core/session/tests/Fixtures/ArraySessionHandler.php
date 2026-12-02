<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Session\Tests\Fixtures;

use TypePhpSkeleton\Contracts\SessionHandlerInterface;

/**
 * 内存会话处理器（测试夹具）：记录写入/销毁次数，便于断言「纯读不写」。
 */
final class ArraySessionHandler implements SessionHandlerInterface
{
    /** @var array<string, string> */
    public array $data = [];

    public int $writes = 0;

    public int $destroys = 0;

    public function read(string $id): string
    {
        return $this->data[$id] ?? '';
    }

    public function write(string $id, string $data): bool
    {
        $this->data[$id] = $data;
        $this->writes++;

        return true;
    }

    public function destroy(string $id): bool
    {
        $this->destroys++;
        if (!array_key_exists($id, $this->data)) {
            return false;
        }
        unset($this->data[$id]);

        return true;
    }

    public function gc(int $maxLifetime): int
    {
        return 0;
    }
}
