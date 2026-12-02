<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Server\Tcp;

/** TCP 监听参数（D3）。enabled=false 或 port=0 即关闭。 */
final class TcpConfig
{
    public function __construct(
        public readonly bool $enabled = true,
        public readonly string $host = '0.0.0.0',
        public readonly int $port = 9502,
        public readonly string $protocol = FrameDecoder::PROTOCOL_LINE,
        public readonly int $maxFrame = 65536,
        public readonly bool $reusePort = false,
    ) {
    }

    public static function fromConfig(bool $reusePort = false): self
    {
        return new self(
            (bool) \TypePhpSkeleton\Config\Repository::get('tcp.enabled', true),
            (string) \TypePhpSkeleton\Config\Repository::get('tcp.host', '0.0.0.0'),
            (int) \TypePhpSkeleton\Config\Repository::get('tcp.port', 9502),
            (string) \TypePhpSkeleton\Config\Repository::get('tcp.protocol', FrameDecoder::PROTOCOL_LINE),
            (int) \TypePhpSkeleton\Config\Repository::get('tcp.max_frame', 65536),
            $reusePort,
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->port > 0;
    }
}
