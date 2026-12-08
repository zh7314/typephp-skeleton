<?php

declare(strict_types=1);

namespace App\Socket;

use TypePhpSkeleton\Socket\Protocol\CommandRouter;

/**
 * 业务命令表：`cmd => 处理函数`。
 *
 * 组件包只提供 `CommandRouter`，不认识任何 IM 命令；映射由 app 注入，
 * 这样 gateway 可以保持完全通用（换业务不用改 gateway）。
 */
final class CommandMap
{
    private static ?\TypePhpSkeleton\Socket\Protocol\CommandRouter $router = null;

    public static function router(): \TypePhpSkeleton\Socket\Protocol\CommandRouter
    {
        if (self::$router !== null) {
            return self::$router;
        }

        self::$router = new CommandRouter([
            'echo' => static fn (string $uid, array $data, array $context): array => ImHandler::echo($uid, $data, $context),
            'msg.send' => static fn (string $uid, array $data, array $context): array => ImHandler::send($uid, $data, $context),
            'msg.pull' => static fn (string $uid, array $data, array $context): array => ImHandler::pull($uid, $data, $context),
            'msg.read' => static fn (string $uid, array $data, array $context): array => ImHandler::read($uid, $data, $context),
            'msg.receipts' => static fn (string $uid, array $data, array $context): array => ImHandler::receipts($uid, $data, $context),
            'conv.subscribe' => static fn (string $uid, array $data, array $context): array => ImHandler::subscribe($uid, $data, $context),
            'conv.unsubscribe' => static fn (string $uid, array $data, array $context): array => ImHandler::unsubscribe($uid, $data, $context),
        ]);

        return self::$router;
    }
}
