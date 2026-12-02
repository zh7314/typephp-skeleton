<?php

declare(strict_types=1);

namespace App\Tcp;

use TypePhpSkeleton\Contracts\TcpHandlerInterface;

/**
 * TCP 回显示例（D3）：`ping` → `pong`，`quit` → 不回包（由客户端关连接），其它回 `echo:<帧>`。
 *
 * 只做协议验收用；真实业务替换这个类即可，监听器与拆帧器不用动。
 */
final class EchoHandler implements TcpHandlerInterface
{
    public function handle(string $frame, string $connectionId): ?string
    {
        if ($frame === 'ping') {
            return 'pong';
        }
        if ($frame === 'quit') {
            return null;
        }

        return 'echo:' . $frame;
    }
}
