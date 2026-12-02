<?php

declare(strict_types=1);

namespace Config;

/**
 * 原生 TCP 服务（D3）：与 HTTP 不同端口，协议由 `PROTOCOL` 决定。
 *
 * - `line`：一行一帧（`\n` 分隔，容忍 `\r\n`），适合 telnet / 命令行调试；
 * - `length_prefix`：4 字节大端长度头 + 负载，适合二进制与定长解析。
 *
 * `ENABLED=false` 或不配置端口即整体关闭。
 */
final class Tcp
{
    public const ENABLED = true;

    public const HOST = '0.0.0.0';

    public const PORT = 9502;

    /** line | length_prefix */
    public const PROTOCOL = 'line';

    /** 单帧上限（字节）：超了直接断连，避免被一个坏长度头顶爆内存 */
    public const MAX_FRAME = 65536;
}
