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

    /**
     * 副本数上限（默认值）。真正的多进程由 entrypoint 启动 N 个副本实现，见 docker/entrypoint.sh。
     *
     * `TYPEPHP_SERVER_WORKERS=auto` 时 entrypoint 取 `min(容器 nproc, TYPEPHP_SERVER_WORKERS_MAX)`；
     * shell 侧的 `TYPEPHP_SERVER_WORKERS_MAX` 默认 4，与本常量保持一致（改一处要同步另一处）。
     *
     * 为什么不在二进制里 fork：AOT 下 `Swoole\Process::signal` 回调不触发、dist 里也没有 pcntl，
     * 进程管理放到 shell 更可靠；每个副本各自 `Co\run` + `SO_REUSEPORT`，内核按连接分流。
     */
    public const WORKER_COUNT = 4;

    /**
     * 是否用 SO_REUSEPORT 监听（多副本必需）。
     *
     * 单副本时开着也无害；entrypoint 在 `TYPEPHP_SERVER_WORKERS>1` 时会自动打开。
     */
    public const REUSE_PORT = false;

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

    /**
     * WebSocket 升级路径（与 HTTP 共用同一端口，SP3：同监听器按路径分流）。
     * 置空字符串可关闭 WS。
     */
    public const WEBSOCKET_PATH = '/ws';
}
