<?php

declare(strict_types=1);

namespace Config;

/**
 * 常驻服务配置（bin 模式骨架）。
 */
final class Server
{
    public const LISTEN_HOST = '0.0.0.0';
    public const LISTEN_PORT = 8080;
    public const WORKER_COUNT = 4;

    /** 静态资源目录（相对运行根；dist 便携包由启动器 cd 到包目录后即 ./public） */
    public const PUBLIC_PATH = 'public';

    /** 运行期可写目录（上传落盘、日志、session 等） */
    public const RUNTIME_PATH = 'runtime';

    /** 是否对文本类响应启用 gzip（客户端支持时） */
    public const HTTP_COMPRESSION = true;

    /**
     * 协程与连接容量（压测前调大；A3 起由 server 包的 ListenConfig 接管）
     * - MAX_COROUTINE：协程上限，单进程事件循环能同时挂起的协程数
     * - MAX_CONN：同时保持的 TCP 连接上限（keep-alive 场景 = 客户端并发数）
     * - BACKLOG：listen backlog
     * - MAX_IDLE_TIME：空闲连接保持秒数
     */
    public const MAX_COROUTINE = 200000;
    public const MAX_CONN = 8192;
    public const BACKLOG = 2048;
    public const MAX_IDLE_TIME = 60;

    /** 优雅停机：收到 SIGTERM 后等待在途请求排空的上限（秒），超时强制退出 */
    public const GRACEFUL_TIMEOUT = 10;

    /**
     * 排水标记文件（相对运行目录）。entrypoint 捕获 SIGTERM 后 touch 它，
     * 服务端 50ms 轮询到即开始 drain（AOT 下信号回调不可用，只能走这条通道）。
     */
    public const DRAIN_FLAG_FILE = 'runtime/drain.flag';
}
