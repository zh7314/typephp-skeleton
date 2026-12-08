<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Gateway;

use TypePhpSkeleton\Contracts\SocketSessionInterface;

/**
 * 鉴权成功后的会话快照（传给业务内部接口的最小信息）。
 */
final class Session implements SocketSessionInterface
{
    /**
     * @param array<string, mixed> $claims
     */
    public function __construct(
        private readonly string $connectionId,
        private readonly string $uid,
        private readonly string $nodeId,
        private readonly array $claims = [],
    ) {
    }

    public function connectionId(): string
    {
        return $this->connectionId;
    }

    public function uid(): string
    {
        return $this->uid;
    }

    public function nodeId(): string
    {
        return $this->nodeId;
    }

    /**
     * @return array<string, mixed>
     */
    public function claims(): array
    {
        return $this->claims;
    }
}
