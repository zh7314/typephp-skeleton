<?php

declare(strict_types=1);

namespace Config;

/**
 * 日志配置（webman `config/log.php` 的 TypePHP 对应物）。
 *
 * 性能约束（A5 实测教训）：per-request 写日志必须走**缓冲处理器**。
 * 直接 `error_log()` 每请求一次 stderr 系统调用，random c=100 从 88.5k 掉到 33.3k。
 */
final class Log
{
    /** 目录（相对运行根；容器内由镜像 WORKDIR 保证可写） */
    public const PATH = 'runtime/logs';

    /** 最低级别：debug / info / notice / warning / error / critical / alert / emergency */
    public const LEVEL = 'info';

    /** 格式：line（人读）/ json（采集器） */
    public const FORMAT = 'line';

    /** 攒够多少字节落盘一次；0 = 每条都落盘（慢，只用于调试） */
    public const FLUSH_BYTES = 8192;

    /** 同时输出一份到 stdout（容器环境配合 docker logs 用） */
    public const STDOUT = false;

    /** 是否记录每个 HTTP 请求的访问日志（关掉可省一条 info 记录/请求） */
    public const HTTP_ACCESS_LOG = false;
}
