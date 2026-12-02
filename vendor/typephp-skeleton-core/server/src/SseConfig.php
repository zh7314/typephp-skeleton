<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server;

/**
 * SSE 监听参数（D5）。path 为空字符串表示关闭 SSE。
 */
final class SseConfig
{
    public function __construct(
        public readonly string $path = '/events',
        public readonly float $heartbeatSeconds = 15.0,
        public readonly int $queueSize = 64,
        public readonly string $channelPrefix = 'sse:',
        public readonly bool $relayEnabled = false,
        public readonly string $relayChannel = 'sse:relay',
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->path !== '';
    }
}
