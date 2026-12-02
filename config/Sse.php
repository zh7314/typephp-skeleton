<?php

declare(strict_types=1);

namespace Config;

/**
 * SSE 长连接（D5）。PATH 置空可关闭（`TYPEPHP_SKELETON_SSE_PATH=`）。
 */
final class Sse
{
    /** 监听路径（与 HTTP 同端口） */
    public const PATH = '/events';

    /** 心跳间隔（秒）：没有消息时发 `: ping` 注释行，兼作断连探测 */
    public const HEARTBEAT_SECONDS = 15.0;

    /** 每连接待发队列长度；满了丢消息（SSE 允许丢，不能阻塞广播方） */
    public const QUEUE_SIZE = 64;

    /** 频道对应的注册表 group 前缀：`sse:<channel>` */
    public const CHANNEL_PREFIX = 'sse:';
}
