<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Contracts;

/**
 * 原生 TCP 业务回调（D3）。
 *
 * 监听器负责拆帧与回写，业务只关心「一帧进、一帧出」：
 * 返回 null 表示不回包（单向通知 / 心跳由上层自己处理）。
 */
interface TcpHandlerInterface
{
    /**
     * @param string $frame 已拆好的完整一帧（line 协议不含换行符）
     * @param string $connectionId 连接标识（进程内唯一，可作会话键）
     *
     * @return string|null 要回写的负载；null = 不回
     */
    public function handle(string $frame, string $connectionId): ?string;
}
